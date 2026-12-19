<?php

namespace Mmedia\LeChat\Models;

use Carbon\Carbon;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Laravel\Ai\Contracts\Agent;
use Mmedia\LeChat\Contracts\ChatParticipantInterface;
use Mmedia\LeChat\Features;
use Mmedia\LeChat\Support\ChatroomParticipants;
use Mmedia\LeChat\Support\MessageFiles;

/**
 * @property int $id
 * @property string|null $name
 * @property string|null $description
 * @property array<string, mixed>|null $metadata
 * @property bool $can_see_messages_before_joined
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read Collection<int, ChatMessage> $messages
 * @property-read ChatMessage|null $latestMessage
 * @property-read Collection<int, ChatParticipant> $participants
 * @property-read Collection<int, ChatParticipant> $participantsWithTrashed
 */
final class Chatroom extends Model
{
    use SoftDeletes;

    /** @var list<string> */
    protected $fillable = [
        'name',
        'description',
        'metadata',
        'can_see_messages_before_joined',
    ];

    // Cast
    /** @var array<string, string> */
    protected $casts = [
        'metadata' => 'array',
        'can_see_messages_before_joined' => 'boolean',
    ];

    protected static function booted(): void
    {
        self::creating(function (Chatroom $chatroom): void {
            $chatroom->can_see_messages_before_joined ??= (bool) config('chat.can_see_messages_before_joined', false);
        });

        self::deleting(function (Chatroom $chatroom): void {
            if ($chatroom->isForceDeleting() && Features::enabled(Features::files())) {
                $chatroom->messages()->whereHas('files')->chunkById(100, function ($messages): void {
                    foreach ($messages as $message) {
                        $message->forceDelete();
                    }
                });
            }
        });
    }

    /**
     * The messages exchanged in this chatroom
     *
     * @return HasMany<ChatMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(ChatMessage::class);
    }

    public function setCanSeeMessagesBeforeJoined(bool $value): void
    {
        $this->update(['can_see_messages_before_joined' => $value]);
    }

    /**
     * Get the latest message in the chatroom.
     *
     * @note this returns the latest message in the chatroom, if any. If you need the latest visible message for a given user, use the scope `withLatestMessageFor`
     *
     * @return HasOne<ChatMessage, $this>
     */
    public function latestMessage(): HasOne
    {
        return $this->hasOne(ChatMessage::class)->latestOfMany();
    }

    // Chatroom
    /** Virtual column set by withLatestMessageFor(). */
    protected $hidden = ['_latest_message_id'];

    /**
     * @return BelongsTo<ChatMessage, $this>
     *
     * @internal Populated through withLatestMessageFor(). */
    public function _latestVisibleMessage(): BelongsTo
    {
        return $this->belongsTo(ChatMessage::class, '_latest_message_id');
    }

    /**
     * Each chatroom has one or more ChatParticipants. The ChatParticipant contains a morph to the user or other model
     *
     * @return HasMany<ChatParticipant, $this>
     */
    public function participants(): HasMany
    {
        $participant = (new ChatParticipant)->setConnection($this->getConnectionName());

        return new ChatroomParticipants($participant->newQuery(), $this, $participant->qualifyColumn('chatroom_id'), $this->getKeyName());
    }

    /**
     * Each chatroom has one or more ChatParticipants. The ChatParticipant contains a morph to the user or other model
     *
     * @return HasMany<ChatParticipant, $this>
     */
    public function participantsWithTrashed(): HasMany
    {
        return $this->participants()->withTrashed();
    }

    /**
     * Eager load `participants` as the room's current participants plus the viewer's own membership if they left,
     * so a viewer who left can tell this room apart from one they were never in.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeWithParticipantsFor(Builder $query, ChatParticipantInterface $viewer): Builder
    {
        return $query->with(['participants' => self::currentParticipantsAnd($viewer)]);
    }

    /**
     * Load `participants` on this room as withParticipantsFor() does.
     */
    public function loadParticipantsFor(ChatParticipantInterface $viewer): static
    {
        return $this->load(['participants' => self::currentParticipantsAnd($viewer)]);
    }

    /**
     * @return Closure(HasMany<ChatParticipant, Chatroom>): void
     */
    private static function currentParticipantsAnd(ChatParticipantInterface $viewer): Closure
    {
        return fn (HasMany $participants) => self::constrainToCurrentParticipantsAnd($participants, $viewer);
    }

    /**
     * Adds one OR to the usual participants lookup, which already reads each room's rows through the chatroom_id index.
     *
     * @param  HasMany<ChatParticipant, Chatroom>  $participants
     */
    private static function constrainToCurrentParticipantsAnd(HasMany $participants, ChatParticipantInterface $viewer): void
    {
        $deletedAt = (new ChatParticipant)->getQualifiedDeletedAtColumn();
        $viewerMembership = ChatParticipant::query()->ofParticipant($viewer)->getQuery();

        $participants->withTrashed()->where(fn ($query) => $query
            ->whereNull($deletedAt)
            ->addNestedWhereQuery($viewerMembership, 'or'));
    }

    /**
     * @param  class-string  $agentClass
     */
    public function addAgent(string $agentClass): ChatParticipant
    {
        if (! is_subclass_of($agentClass, Agent::class)) {
            throw new \InvalidArgumentException('The agent must implement the Laravel AI SDK Agent contract.');
        }

        return $this->getConnection()->transaction(function () use ($agentClass): ChatParticipant {
            $room = self::query()->lockForUpdate()->findOrFail($this->getKey());
            $participant = $room->participants()->withTrashed()->firstOrCreate(
                ['reference_id' => 'ai-agent:'.$agentClass],
                [
                    'display_name' => class_basename($agentClass),
                    'can_see_messages_before_joined' => $room->can_see_messages_before_joined,
                ],
            );
            if ($participant->trashed()) {
                $participant->restore();
            }

            return $participant->setRelation('chatroom', $this);
        });
    }

    /**
     * Send a message to the chatroom as a participant.
     */
    public function sendMessageAs(ChatParticipantInterface $participant, string $message, array $attributes = []): ChatMessage
    {
        $files = $attributes['files'] ?? [];
        unset($attributes['files']);
        $senderId = $participant instanceof ChatParticipant
            ? $participant->getKey()
            : $participant->asParticipantIn($this)->getKey();

        $chatMessage = (new ChatMessage([
            'sender_id' => $senderId,
            'chatroom_id' => $this->getKey(),
        ]))
            ->forceFill($attributes)
            ->setAttribute('message', $message);

        if ($files !== []) {
            return MessageFiles::send($chatMessage, $files);
        }

        $chatMessage->save();

        return $chatMessage;
    }

    /**
     * Send a message as the system, unattached to any participant.
     */
    public function sendMessage(string $message, array $options = []): ChatMessage
    {
        $files = $options['files'] ?? [];
        unset($options['files']);
        $chatMessage = new ChatMessage([
            'sender_id' => null, // No sender, system message
            'chatroom_id' => $this->getKey(),
        ]);
        $chatMessage->setAttribute('message', $message);
        $chatMessage = $chatMessage->forceFill($options);

        if ($files !== []) {
            return MessageFiles::send($chatMessage, $files);
        }

        $chatMessage->save();

        return $chatMessage;
    }

    /**
     * Mark a message as read by a participant.
     *
     * @param  ChatMessage|\DateTime|Carbon|null  $message  If provided, mark as read at the time of the message, otherwise mark as read now.
     */
    public function markAsReadBy(ChatParticipantInterface $participant, ChatMessage|\DateTime|DateTimeInterface|Carbon|null $message = null): bool
    {
        // Get the chat participant for this model in the given chat room
        $chatParticipant = $this->participant($participant, true);
        if (! $chatParticipant) {
            return false; // Not a participant in this chatroom
        }

        // Mark as read at the time of the message or now
        if ($message instanceof ChatMessage) {
            return $chatParticipant->markRead($message);
        } elseif ($message !== null) {
            return $chatParticipant->markReadUntil($this, $message);
        }

        return $chatParticipant->markRead($this);
    }

    /**
     * Add a participant to the chatroom.
     */
    public function addParticipant(ChatParticipantInterface $participant, string $role = 'member'): ChatParticipant
    {
        $chatParticipant = ChatParticipant::withTrashed()->firstOrCreate(
            [
                'chatroom_id' => $this->getKey(),
                'participant_id' => $participant->getKey(),
                'participant_type' => $participant->getMorphClass(),
            ],
            [
                'role' => $role,
                'can_see_messages_before_joined' => $this->can_see_messages_before_joined,
            ],
        );

        if ($chatParticipant->trashed()) {
            $chatParticipant->restore();
        }

        return $chatParticipant;
    }

    /**
     * Add multiple participants to the chatroom.
     *
     * @param  ChatParticipantInterface[]  $participants
     * @return ChatParticipant[]
     */
    public function addParticipants(array $participants, string $role = 'member'): array
    {
        $chatParticipants = [];
        foreach ($participants as $participant) {
            $chatParticipants[] = $this->addParticipant($participant, $role);
        }

        return $chatParticipants;
    }

    /**
     * Remove a participant from the chatroom.
     */
    public function removeParticipant(ChatParticipantInterface $participant): bool
    {
        $chatParticipant = $this->participant($participant);
        if ($chatParticipant) {
            return $chatParticipant->delete();
        }

        return false;
    }

    /**
     * Remove multiple participants from the chatroom.
     *
     * @param  ChatParticipantInterface[]  $participants
     */
    public function removeParticipants(array $participants): bool
    {
        $removed = false;
        foreach ($participants as $participant) {
            $removed |= $this->removeParticipant($participant);
        }

        return $removed;
    }

    /**
     * Sync participants in the chatroom.
     * This will add new participants, remove participants that are no longer present,
     * and leave existing ones untouched.
     *
     * @param  ChatParticipantInterface[]  $participants
     * @return array{added: int[], removed: int[]} An array with the IDs of added and removed ChatParticipant models.
     */
    public function syncParticipants(array $participants, string $role = 'member'): array
    {
        // A helper to create a unique key (e.g., 'App\Models\User:1') for any participant object.
        $makeKey = fn (ChatParticipantInterface $p) => $p->getMorphClass().':'.$p->getKey();

        // 1. Create a map of the NEW participants we want in the room, keyed by their unique identifier.
        //    Example: ['App\Models\User:2' => $user2_object, 'App\Models\User:3' => $user3_object]
        $newParticipantMap = collect($participants)->keyBy($makeKey);

        // 2. Create a map of the CURRENT participants in the database, also keyed by their unique identifier.
        //    We use participant_type and participant_id to build the same key format.
        //    Example: ['App\Models\User:1' => $chatParticipant1, 'App\Models\User:2' => $chatParticipant2]
        $currentParticipantMap = $this->participants()->get()->toBase()->keyBy(
            fn (ChatParticipant $p) => $p->participant_type.':'.$p->participant_id
        );

        // 3. Find which participants to ADD.
        //    These are keys present in the new map but not in the current map.
        $keysToAdd = $newParticipantMap->keys()->diff($currentParticipantMap->keys());
        $participantsToAdd = $newParticipantMap->only($keysToAdd->all());

        // 4. Find which participants to REMOVE.
        //    These are keys present in the current map but not in the new map.
        $keysToRemove = $currentParticipantMap->keys()->diff($newParticipantMap->keys());
        $participantsToRemove = $currentParticipantMap->only($keysToRemove->all());

        $results = [
            'added' => [],
            'removed' => [],
        ];

        // 5. Perform the additions.
        foreach ($participantsToAdd as $participant) {
            $newRecord = $this->addParticipant($participant, $role);
            $results['added'][] = $newRecord->getKey();
        }

        // 6. Perform the removals using removeParticipant
        foreach ($participantsToRemove as $participant) {
            $this->removeParticipant($participant);
            $results['removed'][] = $participant->getKey();
        }

        // Refresh the relation in case it's used again in the same request.
        $this->load('participants');

        return $results;
    }

    /**
     * Check if the chatroom has a participant.
     */
    public function hasParticipant(ChatParticipantInterface $participant, bool $includeTrashed = false): bool
    {
        return $this->participants()->ofParticipant($participant)->when($includeTrashed, fn ($query) => $query->withTrashed())->exists();
    }

    /**
     * Check if the chatroom has a participant, including trashed participants.
     */
    public function hasOrHadParticipant(ChatParticipantInterface $participant): bool
    {
        return $this->hasParticipant($participant, true);
    }

    /**
     * Returns the ChatParticipant instance for the given participant in this chatroom.
     */
    public function participant(ChatParticipantInterface $participant, bool $includeTrashed = false): ?ChatParticipant
    {
        return $this->participants()->ofParticipant($participant)->when($includeTrashed, fn ($query) => $query->withTrashed())->first();
    }

    /**
     * Get chatrooms that have at least the given participants.
     *
     * @param  Builder<static>  $query
     * @param  array<ChatParticipantInterface>  $participants
     * @return Builder<static>
     */
    public function scopeHavingParticipants(
        Builder $query,
        array $participants,
        bool $includeTrashed = false
    ): Builder {
        foreach ($participants as $participant) {
            $query->whereIn(
                $query->getModel()->getQualifiedKeyName(),
                ChatParticipant::query()
                    ->ofParticipant($participant)
                    ->withTrashed($includeTrashed)
                    ->select('chatroom_id')
            );
        }

        return $query;
    }

    /**
     * Chatrooms the participant is in or was in. With $archived, only those they left (true) or are still in (false).
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeOfParticipant(Builder $query, ChatParticipantInterface $participant, ?bool $archived = null): Builder
    {
        if ($archived !== true) {
            return $query->havingParticipants([$participant], $archived === null);
        }

        return $query->whereIn(
            $query->getModel()->getQualifiedKeyName(),
            ChatParticipant::query()->ofParticipant($participant)->onlyTrashed()->select('chatroom_id')
        );
    }

    /**
     * Get the chatrooms that have exactly the given participants.
     *
     * @param  Builder<static>  $query
     * @param  array<ChatParticipantInterface>  $participants
     * @return Builder<static>
     */
    public function scopeHavingExactlyParticipants(
        Builder $query,
        array $participants,
        bool $includeTrashed = false
    ): Builder {
        $total = count($participants);

        return $query->havingParticipants($participants, $includeTrashed)
            ->whereHas(
                'participants',
                null,
                '=',
                $total
            );
    }

    /**
     * Order by the newest activity first: a new message moves its chatroom's `updated_at` forward.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeLatestActivityFirst(Builder $query): Builder
    {
        return $query->orderByDesc($query->qualifyColumn($this->getUpdatedAtColumn()))
            ->orderByDesc($query->getModel()->getQualifiedKeyName());
    }

    /**
     * Chatrooms whose name, or whose current participant's display name, contains the text.
     *
     * $orParticipants adds participant matches with orWhere(), such as names stored on your own model. They are checked
     * in the same pass over each chatroom's participants, which is what a search spends most of its time on.
     *
     * @param  Builder<static>  $query
     * @param  (Closure(Builder<ChatParticipant>): mixed)|null  $orParticipants
     * @return Builder<static>
     */
    public function scopeSearch(Builder $query, string $text, ?Closure $orParticipants = null): Builder
    {
        $pattern = '%'.$text.'%';

        return $query->where(fn (Builder $query) => $query->where($query->qualifyColumn('name'), 'like', $pattern)
            ->orWhereHas('participants', fn (Builder $participants) => $participants->where(function (Builder $matching) use ($pattern, $orParticipants): void {
                $matching->where('display_name', 'like', $pattern);
                if ($orParticipants !== null) {
                    $orParticipants($matching);
                }
            })));
    }

    /**
     * Get participants that morph into models with the Notifiable trait.
     * This is useful for sending notifications to participants.
     *
     * @return Collection<int, ChatParticipant>
     */
    public function getNotifiableParticipants(): Collection
    {
        return $this->participants->filter(
            fn (ChatParticipant $participant) => $participant->is_notifiable
        )->values();
    }

    /**
     * Scope to load unread messages count for a participant.
     *
     * @param  Builder<Chatroom>  $query
     * @return Builder<Chatroom>
     */
    public function scopeWithUnreadMessagesCountFor($query, ChatParticipantInterface $participant)
    {
        return $query->withCount(['messages as unread_messages_count' => function ($query) use ($participant) {
            $query->visibleTo($participant)->unreadBy($participant)->withoutTrashed();
        }]);
    }

    /**
     * Eager load each room's newest message the participant may see, as one bounded lookup per room.
     * Prefer this over with('latestMessage') when you need the latest message for a given participant.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeWithLatestMessageFor(Builder $query, ChatParticipantInterface $participant): Builder
    {
        return $query
            ->addSelect([
                '_latest_message_id' => ChatMessage::query()
                    ->select('id')
                    ->whereColumn('chat_messages.chatroom_id', $query->qualifyColumn('id'))
                    ->visibleTo($participant)
                    ->orderByDesc('created_at')
                    ->orderByDesc('id')
                    ->limit(1),
            ])
            ->with(['_latestVisibleMessage' => fn ($q) => $q->with([
                'sender', 'approvalBatch', ...(Features::enabled(Features::files()) ? ['files'] : []),
            ])])->afterQuery(function ($rooms) {
                $rooms->each(function (Chatroom $room) {
                    $room->setRelation('latestMessage', $room->_latestVisibleMessage);
                    $room->unsetRelation('_latestVisibleMessage');
                });
            });
    }
}
