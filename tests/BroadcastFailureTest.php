<?php

use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Mmedia\LeChat\Events\MessageCreated;
use Mmedia\LeChat\Models\ChatParticipant;
use Mmedia\LeChat\Models\Chatroom;

beforeEach(function () {
    // As when the Pusher or Reverb server is down: "cURL error 7: Failed to connect".
    Broadcast::extend('unreachable', fn () => new class extends Broadcaster
    {
        public function auth($request): mixed
        {
            return null;
        }

        public function validAuthenticationResponse($request, $result): mixed
        {
            return null;
        }

        public function broadcast(array $channels, $event, array $payload = []): void
        {
            throw new BroadcastException('Pusher error: cURL error 7: Failed to connect to 0.0.0.0 port 8080.');
        }
    });
    config(['broadcasting.connections.unreachable' => ['driver' => 'unreachable'], 'broadcasting.default' => 'unreachable']);
    Exceptions::fake();
});

it('keeps chatting and reports the failure when a broadcast cannot be sent', function () {
    $listened = [];
    Event::listen(MessageCreated::class, function (MessageCreated $event) use (&$listened) {
        $listened[] = $event->message->message;
    });

    $room = Chatroom::create(['name' => 'Sockets down']);
    $participant = ChatParticipant::create(['chatroom_id' => $room->getKey(), 'reference_id' => 'agent:sender']);
    $participant->startTyping();
    $message = $room->sendMessageAs($participant, 'Still delivered');
    $participant->delete();

    expect($message->exists)->toBeTrue()
        ->and($listened)->toContain('Still delivered');
    Exceptions::assertReported(BroadcastException::class);
});
