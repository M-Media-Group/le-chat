<?php

use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mmedia\LeChat\Contracts\ChatParticipantInterface;
use Mmedia\LeChat\Features;
use Mmedia\LeChat\Models\ChatMessage;
use Mmedia\LeChat\Models\Chatroom;
use Mmedia\LeChat\Traits\IsChatParticipant;

/** @implements ChatParticipantInterface<SearchTestUser> */
class SearchTestUser extends Authenticatable implements ChatParticipantInterface
{
    use IsChatParticipant;

    protected $table = 'search_test_users';

    protected $guarded = [];
}

beforeEach(function () {
    ChatMessage::flushMessageMode();
    Schema::create('search_test_users', function (Blueprint $table): void {
        $table->id();
        $table->timestamps();
    });
    config(['chat.create_system_messages' => false]);
    $this->withoutMiddleware(Authenticate::class);

    [$this->ana, $this->ben] = [SearchTestUser::create(), SearchTestUser::create()];
    $this->walk = Chatroom::create(['name' => 'Old town walk']);
    $this->walk->addParticipants([$this->ana, $this->ben]);
    $this->boat = Chatroom::create(['name' => 'Boat tour']);
    $this->boat->addParticipants([$this->ana, $this->ben]);
});

afterEach(fn () => ChatMessage::flushMessageMode());

it('finds the messages that contain every word, newest first, with their chatroom', function () {
    $this->ben->sendMessageTo($this->walk, 'Where is the pickup at the hotel?');
    $this->travel(1)->minutes();
    $this->ben->sendMessageTo($this->boat, 'The hotel pickup is at 9');
    $this->ben->sendMessageTo($this->boat, 'Pickup moved to the harbour');

    $found = $this->actingAs($this->ana)->getJson('/api/messages?search=pick%20hotel')->assertOk();

    expect($found->json('data.*.message'))->toBe(['The hotel pickup is at 9', 'Where is the pickup at the hotel?'])
        ->and(collect($found->json('chatrooms'))->pluck('name', 'id')->all())
        ->toEqual([$this->walk->id => 'Old town walk', $this->boat->id => 'Boat tour'])
        ->and(collect($found->json('chatrooms.0.participants'))->pluck('participant_id')->sort()->values()->all())
        ->toBe([$this->ana->id, $this->ben->id])
        ->and($found->json('data.0'))->not->toHaveKey('chatroom');
});

it('searches one chatroom when given chatroom_id', function () {
    $this->ben->sendMessageTo($this->walk, 'Hotel pickup');
    $this->ben->sendMessageTo($this->boat, 'Hotel pickup');
    $this->ben->sendMessageTo($this->boat, 'See you there');

    $found = $this->actingAs($this->ana)->getJson('/api/messages?search=hotel&chatroom_id='.$this->boat->id)->assertOk();

    expect($found->json('data.*.message'))->toBe(['Hotel pickup'])
        ->and($found->json('data.0.chatroom_id'))->toBe($this->boat->id);
});

it('finds only messages the searcher can see', function () {
    $this->ben->sendMessageTo($this->walk, 'Hotel pickup before Cara joined');
    $this->travel(1)->minutes();
    $cara = SearchTestUser::create();
    $this->walk->addParticipant($cara);
    $other = Chatroom::create(['name' => 'Private']);
    $other->addParticipant($this->ben);
    $this->ben->sendMessageTo($other, 'Hotel pickup in a room Cara is not in');

    expect($this->actingAs($cara)->getJson('/api/messages?search=hotel')->assertOk()->json('data'))->toBe([]);
});

it('needs chatroom_id or a search of at least 3 characters', function () {
    $this->actingAs($this->ana);

    $this->getJson('/api/messages')->assertUnprocessable()->assertJsonValidationErrors('chatroom_id');
    $this->getJson('/api/messages?search=ab')->assertUnprocessable()->assertJsonValidationErrors('search');
});

it('refuses to search messages encrypted at rest', function () {
    config(['chat.features' => [...config('chat.features'), Features::encryptMessagesAtRest()]]);
    ChatMessage::flushMessageMode();

    $this->actingAs($this->ana)->getJson('/api/messages?search=hotel')
        ->assertUnprocessable()->assertJsonValidationErrors('search');
    expect(fn () => ChatMessage::query()->search('hotel'))->toThrow(LogicException::class);
});

it('sets chatroom activity from the newest message of the last 90 days when upgrading', function () {
    $migration = require __DIR__.'/../database/migrations/13_set_chatroom_activity_from_messages.php.stub';
    $this->ben->sendMessageTo($this->walk, 'Recent');
    $this->ben->sendMessageTo($this->boat, 'Long ago');
    $recent = now()->subDays(3)->startOfSecond();
    DB::table('chat_messages')->where('message', 'Recent')->update(['created_at' => $recent]);
    DB::table('chat_messages')->where('message', 'Long ago')->update(['created_at' => now()->subDays(100)]);
    DB::table('chatrooms')->update(['updated_at' => now()->subYear()->startOfSecond()]);
    $empty = Chatroom::create(['name' => 'No messages']);
    $emptyUpdatedAt = $empty->fresh()->updated_at;

    $migration->up();
    $migration->up();

    expect($this->walk->fresh()->updated_at->equalTo($recent))->toBeTrue()
        ->and($this->boat->fresh()->updated_at->equalTo(now()->subYear()->startOfSecond()))->toBeTrue()
        ->and($empty->fresh()->updated_at->equalTo($emptyUpdatedAt))->toBeTrue();
});
