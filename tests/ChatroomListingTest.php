<?php

use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mmedia\LeChat\Contracts\ChatParticipantInterface;
use Mmedia\LeChat\Models\Chatroom;
use Mmedia\LeChat\Traits\IsChatParticipant;

/** @implements ChatParticipantInterface<ListingTestUser> */
class ListingTestUser extends Authenticatable implements ChatParticipantInterface
{
    use IsChatParticipant;

    protected $table = 'listing_test_users';

    protected $guarded = [];
}

beforeEach(function () {
    Schema::create('listing_test_users', function (Blueprint $table): void {
        $table->id();
        $table->timestamps();
    });
    config(['chat.create_system_messages' => false]);
    $this->withoutMiddleware(Authenticate::class);

    [$this->ana, $this->ben] = [ListingTestUser::create(), ListingTestUser::create()];
});

/** @return list<Chatroom> rooms Ana is in, created a minute apart, the first one oldest */
function roomsForAna(object $test, int $count): array
{
    return collect(range(1, $count))->map(function (int $number) use ($test): Chatroom {
        $test->travel(1)->minutes();
        $room = Chatroom::create(['name' => "Room {$number}"]);
        $room->addParticipant($test->ana);

        return $room;
    })->all();
}

it('moves a chatroom forward when a message is sent in it', function () {
    [$room] = roomsForAna($this, 1);

    $this->travel(5)->minutes();
    $this->ana->sendMessageTo($room, 'Hello');

    expect($room->fresh()->updated_at->toDateTimeString())->toBe(now()->toDateTimeString());
});

it('lists chatrooms by latest activity, 25 to a page', function () {
    $rooms = roomsForAna($this, 26);
    $this->travel(1)->minutes();
    $this->ana->sendMessageTo($rooms[0], 'The oldest room is the most active now');

    $first = $this->actingAs($this->ana)->getJson('/api/chatrooms')->assertOk();

    expect($first->json('data'))->toHaveCount(25)
        ->and($first->json('data.0.name'))->toBe('Room 1')
        ->and($first->json('data.0.latest_message.message'))->toBe('The oldest room is the most active now')
        ->and($first->json('data.1.name'))->toBe('Room 26')
        ->and($first->json('meta.next_cursor'))->not->toBeNull();

    $second = $this->getJson('/api/chatrooms?cursor='.$first->json('meta.next_cursor'))->assertOk();

    expect($second->json('data'))->toHaveCount(1)
        ->and($second->json('data.0.name'))->toBe('Room 2')
        ->and($second->json('data.0.unread_messages_count'))->toBe(0)
        ->and($second->json('data.0.participants.0.participant_id'))->toBe($this->ana->id)
        ->and($second->json('meta.next_cursor'))->toBeNull();
});

it('lists a page of chatrooms with the same number of queries however many chatrooms there are', function () {
    $queriesFor = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->ana)->getJson('/api/chatrooms')->assertOk();

        return count(DB::getQueryLog());
    };

    $few = roomsForAna($this, 2);
    $few[0]->addParticipant($this->ben);
    $this->ben->sendMessageTo($few[0], 'Hi');
    $withFew = $queriesFor();

    roomsForAna($this, 20);

    expect($queriesFor())->toBe($withFew);
});

it('searches chatrooms by name and participant display name', function () {
    [$walk, $boat, $bus] = roomsForAna($this, 3);
    $walk->update(['name' => 'Old town walk']);
    $boat->participants()->create(['display_name' => 'Anna Jónsdóttir (WhatsApp)', 'reference_id' => 'guest-1']);
    $bus->update(['name' => 'Airport bus']);
    $stranger = Chatroom::create(['name' => 'Another town walk']);
    $stranger->addParticipant($this->ben);

    $this->actingAs($this->ana);

    expect($this->getJson('/api/chatrooms?search=town')->assertOk()->json('data.*.id'))->toBe([$walk->id])
        ->and($this->getJson('/api/chatrooms?search=anna j')->assertOk()->json('data.*.id'))->toBe([$boat->id]);
    $this->getJson('/api/chatrooms?search=a')->assertUnprocessable()->assertJsonValidationErrors('search');
});

it('shows a chatroom with its newest 50 messages, oldest first', function () {
    [$room] = roomsForAna($this, 1);
    $room->addParticipant($this->ben);
    foreach (range(1, 51) as $number) {
        $this->travel(1)->seconds();
        $this->ben->sendMessageTo($room, "Message {$number}");
    }

    $messages = $this->actingAs($this->ana)->getJson('/api/chatrooms/'.$room->id)->assertOk()->json('data.messages');

    expect($messages)->toHaveCount(50)
        ->and($messages[0]['message'])->toBe('Message 2')
        ->and($messages[49]['message'])->toBe('Message 51');
});

it('pages the messages of a chatroom, the newest first', function () {
    [$room] = roomsForAna($this, 1);
    $room->addParticipant($this->ben);
    foreach (range(1, 51) as $number) {
        $this->travel(1)->seconds();
        $this->ben->sendMessageTo($room, "Message {$number}");
    }

    $first = $this->actingAs($this->ana)->getJson('/api/messages?chatroom_id='.$room->id)->assertOk();

    expect($first->json('data'))->toHaveCount(50)
        ->and($first->json('data.0.message'))->toBe('Message 51')
        ->and($first->json('data.49.message'))->toBe('Message 2');

    $second = $this->getJson('/api/messages?chatroom_id='.$room->id.'&cursor='.$first->json('meta.next_cursor'))->assertOk();

    expect($second->json('data.*.message'))->toBe(['Message 1'])
        ->and($second->json('meta.next_cursor'))->toBeNull();
});

it('pages only the messages the viewer can see, in chatrooms they are or were in', function () {
    [$room] = roomsForAna($this, 1);
    $this->ana->sendMessageTo($room, 'Before Ben joined');
    $this->travel(1)->minutes();
    $room->addParticipant($this->ben);
    $this->travel(1)->minutes();
    $this->ana->sendMessageTo($room, 'After Ben joined');

    expect($this->actingAs($this->ben)->getJson('/api/messages?chatroom_id='.$room->id)->assertOk()->json('data.*.message'))
        ->toBe(['After Ben joined']);

    $stranger = ListingTestUser::create();
    $this->actingAs($stranger)->getJson('/api/messages?chatroom_id='.$room->id)->assertForbidden();
    $this->getJson('/api/messages')->assertUnprocessable()->assertJsonValidationErrors('chatroom_id');
});

it('adds participant matches of the app to the search', function () {
    [$withBen, $withoutBen] = roomsForAna($this, 2);
    $withBen->addParticipant($this->ben);

    $found = Chatroom::havingParticipants([$this->ana])
        ->search('no such name', fn ($participants) => $participants->orWhere('participant_id', $this->ben->id))
        ->pluck('id')->all();

    expect($found)->toBe([$withBen->id]);
});

it('lists only the chatrooms the viewer left with archived=true, only the others with archived=false', function () {
    [$current, $left] = roomsForAna($this, 2);
    $left->removeParticipant($this->ana);

    $this->actingAs($this->ana);

    expect($this->getJson('/api/chatrooms')->assertOk()->json('data.*.id'))->toBe([$left->id, $current->id])
        ->and($this->getJson('/api/chatrooms?archived=true')->assertOk()->json('data.*.id'))->toBe([$left->id])
        ->and($this->getJson('/api/chatrooms?archived=false')->assertOk()->json('data.*.id'))->toBe([$current->id]);
});
