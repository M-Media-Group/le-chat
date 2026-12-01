<?php

namespace Mmedia\LeChat\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Broadcast;
use Mmedia\LeChat\Http\Resources\ChatParticipantResource;
use Mmedia\LeChat\Models\ChatParticipant;

/** A broadcast that cannot be sent is reported, never thrown, so the chat keeps working without its socket server. */
class BaseParticipantEvent implements ShouldBroadcastNow, ShouldRescue
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * The participant that was created.
     *
     * @var ChatParticipant
     */
    public $participant;

    /**
     * Create a new event instance.
     */
    public function __construct(ChatParticipant $participant)
    {
        $this->participant = $participant;
        if (Broadcast::socket()) {
            $this->dontBroadcastToCurrentUser();
        }
    }

    /**
     * Get what to broadcast
     *
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {

        return ChatParticipantResource::make($this->participant)->resolve();
    }

    /**
     * Get the channels the event should broadcast on.
     *
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        $this->participant->loadMissing('chatroom');

        return [
            new PresenceChannel($this->participant->chatroom->broadcastChannel()),
        ];
    }
}
