<?php

namespace Mmedia\LeChat\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\EncryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\ArrayObject as EloquentArrayObject;
use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Casts\Attribute as CastsAttribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use LogicException;
use Mmedia\LeChat\Contracts\ChatParticipantInterface;
use Mmedia\LeChat\Events\MessageCreated;
use Mmedia\LeChat\Events\MessageUpdated;
use Mmedia\LeChat\Features;
use Mmedia\LeChat\Support\ChatMentions;
use Mmedia\LeChat\Support\MessageBlocks;
use Mmedia\LeChat\Traits\BelongsToChatroom;
use Mmedia\LeChat\Traits\OverwriteDeletes;

/**
 * @property int $id
 * @property int|null $sender_id
 * @property int $chatroom_id
 * @property int|null $reply_to_id
 * @property EloquentArrayObject|null $metadata
 * @property list<array{schema_version: 1, type: 'section', block_id: string, text: string, location?: array{latitude: float, longitude: float}}|array{schema_version: 1, type: 'actions', block_id: string, elements: list<array{type: 'button', action_id: string, text: string}>}>|null $blocks
 * @property int $version
 * @property Carbon|null $edited_at
 * @property Carbon|null $deleted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read ChatParticipant|null $sender
 * @property-read Collection<int, ChatMessage> $replies
 * @property-read Collection<int, ChatFile> $files
 * @property-read ChatApprovalBatch|null $approvalBatch
 * @property-read ChatMessage|null $parentMessage
 * @property-read Chatroom|null $chatroom
 */
final class ChatMessage extends Model
{
    use BelongsToChatroom, OverwriteDeletes, SoftDeletes {
        OverwriteDeletes::runSoftDelete insteadof SoftDeletes;
        OverwriteDeletes::restore insteadof SoftDeletes;
    }

    /** Shortest word in a MySQL or MariaDB FULLTEXT index (InnoDB's innodb_ft_min_token_size default). */
    private const FULLTEXT_MIN_WORD_LENGTH = 3;

    /**
     * InnoDB's default FULLTEXT stopwords (INFORMATION_SCHEMA.INNODB_FT_DEFAULT_STOPWORD), as long as the shortest word.
     * They are not in the index, and a search that requires one matches nothing. A server with its own stopword table
     * (innodb_ft_server_stopword_table) skips other words.
     */
    private const FULLTEXT_STOPWORDS = ['about', 'are', 'com', 'for', 'from', 'how', 'that', 'the', 'this', 'und', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'www'];

    /** @var list<string> */
    protected $fillable = [
        'chatroom_id',
        'sender_id',
        'message',
        'reply_to_id',
        'metadata',
        'blocks',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'metadata' => AsArrayObject::class,
        'version' => 'integer',
        'edited_at' => 'datetime',
    ];

    /**
     * The attributes that will be set, and to what they will be set to, on soft delete.
     *
     * @var array<string, mixed>
     */
    protected $deletable = [
        'message' => null,
        'blocks' => null,
    ];

    // Events
    /** @var array<string, class-string> */
    protected $dispatchesEvents = [
        'created' => MessageCreated::class,
        'updated' => MessageUpdated::class,
    ];

    private bool $createdEventDeferred = false;

    public function deferCreatedEvent(): void
    {
        $this->createdEventDeferred = true;
    }

    protected function fireCustomModelEvent($event, $method): ?array
    {
        if ($event === 'created' && $this->createdEventDeferred) {
            return null;
        }

        return parent::fireCustomModelEvent($event, $method);
    }

    protected static function booted(): void
    {
        self::saving(function (ChatMessage $message): void {
            if ($message->isDirty('blocks') && blank($message->message) && $message->blocks !== null) {
                $message->message = MessageBlocks::fallback($message->blocks);
            }
            if ($message->isDirty('message') || $message->isDirty('blocks')) {
                ChatMentions::validate($message);
            }
        });

        // Chatroom lists put the latest activity first (Chatroom::scopeLatestActivityFirst()).
        self::created(fn (ChatMessage $message) => $message->chatroom()->touch());

        self::deleting(function (ChatMessage $message): void {
            if (Features::enabled(Features::files())) {
                $files = $message->files()->orderBy('chat_files.id')->lockForUpdate()->get();
                $message->files()->detach();
                foreach ($files as $file) {
                    if (! $file->messages()->exists()) {
                        $file->update(['expires_at' => now()->addHours(config('chat-options.files.unshared_ttl_hours', 24))]);
                    }
                }
            }
            $batches = ChatApprovalBatch::query()->where('status', 'pending')
                ->where(fn ($query) => $query->where('requester_message_id', $message->getKey())->orWhere('assistant_message_id', $message->getKey()))
                ->get();
            foreach ($batches as $batch) {
                $updated = ChatApprovalBatch::query()->whereKey($batch->id)->where('status', 'pending')
                    ->update(['status' => 'cancelled', 'failure_reason' => 'The requester or assistant message was deleted.']);
                if ($updated !== 0 && $batch->assistant_message_id !== $message->getKey() && ($assistant = ChatMessage::find($batch->assistant_message_id)) !== null) {
                    $assistant->load('approvalBatch');
                    $assistant->getConnection()->afterCommit(fn () => MessageUpdated::dispatch($assistant));
                }
            }
            $message->unsetRelation('files');
            $message->setAttribute('blocks', null);
        });
    }

    /** @return BelongsToMany<ChatFile, $this> */
    public function files(): BelongsToMany
    {
        return $this->belongsToMany(ChatFile::class, 'chat_message_files')->withPivot('position')->orderByPivot('position');
    }

    /** @return HasOne<ChatApprovalBatch, $this> */
    public function approvalBatch(): HasOne
    {
        return $this->hasOne(ChatApprovalBatch::class, 'assistant_message_id')->latestOfMany('generation');
    }

    public function delete(): ?bool
    {
        return $this->getConnection()->transaction(fn () => parent::delete());
    }

    /**
     * Removes the global scope for soft deletes.
     *
     * @return void
     */
    public static function bootSoftDeletes() {}

    /**
     * The sender of this message
     *
     * @return BelongsTo<ChatParticipant, $this>
     */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(ChatParticipant::class, 'sender_id')->withTrashed();
    }

    /**
     * The direct, 1-level deep replies to this message.
     *
     * @return HasMany<ChatMessage, $this>
     */
    public function replies(): HasMany
    {
        return $this->hasMany(ChatMessage::class, 'reply_to_id');
    }

    /**
     * The message that the current message is replying to
     *
     * @return BelongsTo<ChatMessage, $this>
     */
    public function parentMessage(): BelongsTo
    {
        return $this->belongsTo(ChatMessage::class, 'reply_to_id');
    }

    /**
     * Mark the message as read by a participant.
     */
    public function markAsReadBy(ChatParticipantInterface $participant): bool
    {
        // Mark the message as read by the participant
        return $participant->markRead($this);
    }

    public function replyAs(ChatParticipantInterface $participant, string $content, array $messageConfiguration = []): ChatMessage
    {
        return $participant->replyTo($this, $content, $messageConfiguration);
    }

    public function updateContent(int $expectedVersion, array $attributes): bool
    {
        $attributes = array_intersect_key($attributes, array_flip(['message', 'blocks']));
        if ($attributes === []) {
            throw new \InvalidArgumentException('Message content is required.');
        }

        $this->forceFill($attributes);
        if (array_key_exists('blocks', $attributes) && $attributes['blocks'] !== null && blank($attributes['message'] ?? null)) {
            $this->message = MessageBlocks::fallback($this->blocks);
        }
        ChatMentions::validate($this);

        $now = $this->freshTimestamp();
        $stored = $this->getAttributes();
        $updates = array_intersect_key($stored, $attributes);
        if (array_key_exists('blocks', $attributes) && ! array_key_exists('message', $attributes)) {
            $updates['message'] = $stored['message'];
        }
        $updates['version'] = $expectedVersion + 1;
        $updates['edited_at'] = $this->fromDateTime($now);
        $updates['updated_at'] = $this->fromDateTime($now);

        $updated = $this->getConnection()->table($this->getTable())
            ->where('id', $this->getKey())
            ->where('version', $expectedVersion)
            ->whereNull('deleted_at')
            ->update($updates);

        if ($updated === 0) {
            return false;
        }

        $this->refresh();
        $this->getConnection()->afterCommit(fn () => MessageUpdated::dispatch($this));

        return true;
    }

    private static ?array $messageMode = null;

    public static function flushMessageMode(): void // for tests that toggle the flags
    {
        self::$messageMode = null;
    }

    private static function messageMode(): array
    {
        if (self::$messageMode === null) {
            $encrypt = Features::enabled(Features::encryptMessagesAtRest());

            self::$messageMode = [
                'encrypt' => $encrypt,
                'soft' => $encrypt && Features::optionEnabled(Features::encryptMessagesAtRest(), 'return_failed_decrypt'),
            ];
        }

        return self::$messageMode;
    }

    protected function blocks(): CastsAttribute
    {
        return CastsAttribute::make(
            get: static function (?string $value): ?array {
                if ($value === null) {
                    return null;
                }

                $decoded = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
                if (is_string($decoded)) {
                    return decrypt($decoded);
                }

                if (self::messageMode()['encrypt'] && ! self::messageMode()['soft']) {
                    throw new DecryptException('Message blocks are not encrypted.');
                }

                return $decoded;
            },
            set: static function (?array $blocks): ?string {
                if ($blocks === null) {
                    return null;
                }

                $blocks = MessageBlocks::validate($blocks);

                return json_encode(self::messageMode()['encrypt'] ? encrypt($blocks) : $blocks, JSON_THROW_ON_ERROR);
            },
        );
    }

    /**
     * Get the message attribute, decrypting it if encryption is enabled.
     *
     * @return CastsAttribute<string, string|null>
     *
     * @throws DecryptException
     * @throws EncryptException
     */
    protected function message(): CastsAttribute
    {
        return CastsAttribute::make(
            get: static function (?string $value): string {
                if ($value === null) {
                    return '';
                }

                $mode = self::messageMode();

                if (! $mode['encrypt']) {
                    return $value;
                }

                // Soft mode: a value that isn't an encrypted payload would only throw and fall back, so skip the exception.
                if ($mode['soft'] && ! str_starts_with($value, 'eyJ')) {
                    return $value;
                }

                try {
                    return decrypt($value);
                } catch (DecryptException $e) {
                    return $mode['soft'] ? $value : throw $e;
                }
            },
            set: static fn (?string $value): ?string => self::messageMode()['encrypt'] && $value !== null ? encrypt($value) : $value,
        )->shouldCache();
    }

    /**
     * Scope where can be read by a given participant - e.g. the message was posted after the participant joined the chatroom.
     *
     * @param  Builder<ChatMessage>  $query
     * @return Builder<ChatMessage>
     */
    public function scopeSentBy(Builder $query, ChatParticipantInterface $participant): Builder
    {
        return $query->whereIn(
            $query->getModel()->qualifyColumn('sender_id'),
            ChatParticipant::query()->ofParticipant($participant)->select('id')
        );
    }

    /**
     * Messages that contain every word of the text, each word also matching the start of a longer word.
     *
     * On MySQL and MariaDB through the FULLTEXT index on `message`, which leaves out words shorter than 3 letters and
     * stopwords such as "the", so the search leaves them out too. Elsewhere through LIKE, which reads every message.
     *
     * @param  Builder<ChatMessage>  $query
     * @return Builder<ChatMessage>
     *
     * @throws LogicException when messages are encrypted at rest: the database holds only encrypted text.
     */
    public function scopeSearch(Builder $query, string $text): Builder
    {
        if (self::messageMode()['encrypt']) {
            throw new LogicException('Messages encrypted at rest cannot be searched.');
        }

        $fullText = in_array($this->getConnection()->getDriverName(), ['mysql', 'mariadb'], true);
        $words = array_filter(
            preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [],
            fn (string $word): bool => ! $fullText
                || (mb_strlen($word) >= self::FULLTEXT_MIN_WORD_LENGTH && ! in_array(mb_strtolower($word), self::FULLTEXT_STOPWORDS, true)),
        );
        $column = $query->qualifyColumn('message');

        if ($words === []) {
            return $query->whereRaw('1 = 0');
        }

        if ($fullText) {
            return $query->whereFullText($column, '+'.implode('* +', $words).'*', ['mode' => 'boolean']);
        }

        foreach ($words as $word) {
            $query->where($column, 'like', "%{$word}%");
        }

        return $query;
    }

    /**
     * Scope where can be read by a given participant - e.g. the message was posted after the participant joined the chatroom.
     *
     * @param  Builder<ChatMessage>  $query
     * @return Builder<ChatMessage>
     */
    public function scopeVisibleTo(
        Builder $query,
        ChatParticipantInterface $participant,
        bool $includeLeftChatrooms = true,
        ?bool $includeBeforeJoined = null
    ): Builder {
        return $query->whereHas(
            'chatroom',
            function ($query) use ($participant, $includeLeftChatrooms) {
                return $query->havingParticipants([$participant], $includeLeftChatrooms);
            }
        )
            ->beforeParticipantDeleted($participant)
            ->when(
                $includeBeforeJoined !== true,
                function (Builder $query) use ($participant, $includeBeforeJoined): Builder {
                    return $query->where(function (Builder $query) use ($participant, $includeBeforeJoined): void {
                        $query->afterParticipantJoined($participant);

                        if ($includeBeforeJoined === null) {
                            $query->orWhereIn($query->getModel()->qualifyColumn('chatroom_id'), ChatParticipant::withTrashed()
                                ->ofParticipant($participant)
                                ->where('can_see_messages_before_joined', true)
                                ->select('chatroom_id'));
                        }
                    });
                }
            );
    }

    /**
     * Scope where messages are after the participant joined the chatroom.
     *
     * @internal
     *
     * @param  Builder<ChatMessage>  $query
     * @return Builder<ChatMessage>
     */
    public function scopeAfterParticipantJoined(
        Builder $query,
        ChatParticipantInterface $participant
    ): Builder {
        $instance = new ChatParticipant;
        $selfInstance = new self;

        if ($participant instanceof ChatParticipant) {
            return $query->where(
                $selfInstance->getQualifiedCreatedAtColumn(),
                '>=',
                $participant->getAttribute($participant->getCreatedAtColumn())
            );
        }

        return $query->where($selfInstance->getQualifiedCreatedAtColumn(), '>=', function ($query) use ($participant, $instance) {
            $this->selectParticipantColumn($query, $instance->getQualifiedCreatedAtColumn(), $participant);
        });
    }

    /**
     * Scope where messages are before the participant was deleted.
     *
     * @param  Builder<ChatMessage>  $query
     * @return Builder<ChatMessage>
     */
    public function scopeBeforeParticipantDeleted(
        $query,
        ChatParticipantInterface $participant
    ) {
        $instance = new ChatParticipant;
        $selfInstance = new self;

        if ($participant instanceof ChatParticipant) {
            $deletedAt = $participant->getAttribute($participant->getDeletedAtColumn());

            return $query->when(
                $deletedAt !== null,
                fn ($query) => $query->where($selfInstance->getQualifiedCreatedAtColumn(), '<=', $deletedAt)
            );
        }

        return $query->where(function ($query) use ($participant, $selfInstance, $instance) {
            $query->where($selfInstance->getQualifiedCreatedAtColumn(), '<=', function ($query) use ($participant, $instance) {
                $this->selectParticipantColumn($query, $instance->getQualifiedDeletedAtColumn(), $participant);
            })->orWhereRaw(...$this->participantColumnIsNullSql($instance->getQualifiedDeletedAtColumn(), $participant));
        });
    }

    /**
     * Returns messages created after the given participant's read timestamp.
     *
     * @param  Builder<ChatMessage>  $query
     * @return Builder<ChatMessage>
     */
    public function scopeUnreadBy(
        Builder $query,
        ChatParticipantInterface $participant
    ): Builder {
        $instance = new ChatParticipant;
        $selfInstance = new self;

        if ($participant instanceof ChatParticipant) {
            return $participant->read_at === null
                ? $query
                : $query->where($selfInstance->getQualifiedCreatedAtColumn(), '>', $participant->read_at);
        }

        return $query->where(function ($query) use ($participant, $selfInstance, $instance) {
            $query->where($selfInstance->getQualifiedCreatedAtColumn(), '>', function ($query) use ($participant, $instance) {
                $this->selectParticipantColumn($query, $instance->qualifyColumn('read_at'), $participant);
            })->orWhereRaw(...$this->participantColumnIsNullSql($instance->qualifyColumn('read_at'), $participant));
        });
    }

    /**
     * Select a column of the participant row belonging to this message's chatroom.
     *
     * @param  \Illuminate\Database\Query\Builder  $query
     */
    private function selectParticipantColumn($query, string $column, ChatParticipantInterface $participant): void
    {
        $instance = new ChatParticipant;

        $query->select($column)
            ->from($instance->getTable())
            ->whereColumn('chatroom_id', $this->qualifyColumn('chatroom_id'))
            ->where('participant_id', $participant->getKey())
            ->where('participant_type', $participant->getMorphClass());
    }

    /**
     * SQL and bindings checking that the participant's column is NULL.
     *
     * @return array{0: string, 1: array<int, mixed>}
     */
    private function participantColumnIsNullSql(string $column, ChatParticipantInterface $participant): array
    {
        $instance = new ChatParticipant;

        return ['(
                SELECT '.$column.'
                FROM '.$instance->getTable().'
                WHERE '.$instance->getTable().'.chatroom_id = '.$this->qualifyColumn('chatroom_id').'
                  AND participant_id = ?
                  AND participant_type = ?
            ) IS NULL', [$participant->getKey(), $participant->getMorphClass()]];
    }

    /** @var array<string, list<string>> Selectable columns without metadata, per connection and table. */
    private static array $columnsWithoutMetadata = [];

    /**
     * Metadata can be huge. This scope leaves it out of the select to improve performance.
     *
     * NOTE: calling this scope after a select() will discard those previously selected columns
     *
     * @param  Builder<ChatMessage>  $query
     * @return Builder<ChatMessage>
     */
    public function scopeWithoutMetadata(Builder $query): Builder
    {
        $key = $this->getConnection()->getName().'.'.$this->getTable();

        $columns = self::$columnsWithoutMetadata[$key] ??= array_values(array_diff(
            $this->getConnection()->getSchemaBuilder()->getColumnListing($this->getTable()),
            ['metadata'],
        ));

        return $query->select(array_map($this->qualifyColumn(...), $columns));
    }
}
