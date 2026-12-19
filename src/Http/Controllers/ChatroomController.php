<?php

namespace Mmedia\LeChat\Http\Controllers;

use Closure;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\WithRelations;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Mmedia\LeChat\Ai\ApprovalBatches;
use Mmedia\LeChat\Contracts\ChatParticipantInterface;
use Mmedia\LeChat\Events\BlockInteracted;
use Mmedia\LeChat\Features;
use Mmedia\LeChat\Http\Resources\ChatroomResource;
use Mmedia\LeChat\Http\Resources\MessageResource;
use Mmedia\LeChat\Models\ChatApprovalBatch;
use Mmedia\LeChat\Models\ChatMessage;
use Mmedia\LeChat\Models\ChatParticipant;
use Mmedia\LeChat\Models\Chatroom;
use Mmedia\LeChat\Support\MessageBlocks;
use Mmedia\LeChat\Support\StatementTimeLimit;

class ChatroomController extends Controller
{
    /** Validation for the chatroom list's `search`. */
    public const SEARCH_RULES = 'sometimes|string|min:2|max:100';

    /** Chatrooms on one page of the list. */
    public const CHATROOMS_PER_PAGE = 25;

    /** Messages on one page of a chatroom, and in the chatroom when it is shown. */
    public const MESSAGES_PER_PAGE = 50;

    /**
     * List the chatrooms the user is or was in, the latest activity first, by cursor.
     *
     * `search` keeps the chatrooms whose name, or whose participant's display name, contains it. `archived=true`
     * keeps only the chatrooms the user left, whose messages up to then stay readable; `archived=false` only the others.
     *
     * @return AnonymousResourceCollection<ChatroomResource>
     *
     * @response AnonymousResourceCollection<CursorPaginator<int, ChatroomResource>>
     */
    #[WithRelations(ChatroomResource::class, ['participants'])]
    #[QueryParameter('archived', description: '`true`: only the chatrooms the user left. `false`: only those they are in. Absent: both.', type: 'bool')]
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $this->participantUser($request);
        $search = $request->validate(['search' => self::SEARCH_RULES, 'cursor' => 'sometimes|string'])['search'] ?? null;

        $page = $this->chatroomPage(
            Chatroom::ofParticipant($user, $request->filled('archived') ? $request->boolean('archived') : null)->when($search !== null, fn (Builder $chatrooms) => $chatrooms->search($search)),
            fn (Builder $chatrooms) => $chatrooms->withParticipantsFor($user)->withLatestMessageFor($user)->withUnreadMessagesCountFor($user),
        );

        return ChatroomResource::collection($page);
    }

    /**
     * Show a chatroom with its participants and its newest messages the user can see, oldest first.
     */
    public function show(Request $request, Chatroom $chatroom): ChatroomResource|JsonResponse
    {
        $user = $this->participantUser($request);

        $this->abortUnlessHasOrHadParticipant($chatroom, $user);

        $chatroom->loadParticipantsFor($user)
            ->setRelation('messages', $this->newestMessages($chatroom, $user)->limit(static::MESSAGES_PER_PAGE)->get()->reverse()->values())
            ->loadCount(['messages as unread_messages_count' => function ($query) use ($user) {
                $query->visibleTo($user)->unreadBy($user)->withoutTrashed();
            }]);

        return new ChatroomResource($chatroom);
    }

    /**
     * List the messages the user can see, the newest first, by cursor: those of `chatroom_id`, or those that contain
     * every word of `search`, in `chatroom_id` or in every chatroom the user is or was in.
     *
     * A search adds `chatrooms`, the chatrooms of the messages found. It answers 422 when it takes too long, or when
     * messages are encrypted at rest.
     *
     * @return AnonymousResourceCollection<MessageResource>
     *
     * @response array{data: list<MessageResource>, links: array{first: string|null, last: string|null, prev: string|null, next: string|null}, meta: array{path: string, per_page: int, next_cursor: string|null, prev_cursor: string|null}, chatrooms?: list<ChatroomResource>}
     */
    public function indexMessages(Request $request): AnonymousResourceCollection
    {
        $user = $this->participantUser($request);
        $validated = $request->validate([
            'chatroom_id' => 'required_without:search|integer',
            'search' => Features::enabled(Features::encryptMessagesAtRest()) ? 'prohibited' : 'sometimes|string|min:3|max:100',
            'cursor' => 'sometimes|string',
        ], ['search.prohibited' => 'Messages encrypted at rest cannot be searched.']);

        $chatroom = isset($validated['chatroom_id']) ? Chatroom::query()->findOrFail($validated['chatroom_id']) : null;
        if ($chatroom !== null) {
            $this->abortUnlessHasOrHadParticipant($chatroom, $user);
        }
        $messages = $this->newestMessages($chatroom, $user);

        if (! isset($validated['search'])) {
            return MessageResource::collection($messages->cursorPaginate(static::MESSAGES_PER_PAGE)->withQueryString());
        }

        try {
            $page = StatementTimeLimit::run(
                $messages->getConnection(),
                (float) config('chat.search_time_limit', 2),
                fn () => $messages->search($validated['search'])->cursorPaginate(static::MESSAGES_PER_PAGE)->withQueryString(),
            );
        } catch (QueryException $exception) {
            throw StatementTimeLimit::exceeded($exception)
                ? ValidationException::withMessages(['search' => 'Too many messages contain these words. Add another word.'])
                : $exception;
        }

        $chatrooms = Chatroom::query()
            ->whereKey($page->getCollection()->pluck('chatroom_id')->unique()->values()->all())
            ->withParticipantsFor($user)
            ->get();

        return MessageResource::collection($page)->additional(['chatrooms' => $this->searchedChatrooms($chatrooms)]);
    }

    /**
     * Format the chatrooms of the messages a search found. Override it to use your own resource.
     *
     * @param  EloquentCollection<int, Chatroom>  $chatrooms
     * @return AnonymousResourceCollection<ChatroomResource>
     */
    protected function searchedChatrooms(EloquentCollection $chatrooms): AnonymousResourceCollection
    {
        return ChatroomResource::collection($chatrooms);
    }

    /**
     * Store a newly created chatroom in storage.
     */
    public function store(Request $request): JsonResponse
    {
        $user = $this->participantUser($request);

        $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
        ]);

        $chatroom = Chatroom::create($request->only('name', 'description'));

        $chatroom->addParticipant($user, 'admin');

        return response()->json(new ChatroomResource($chatroom), 201);
    }

    /**
     * Update the specified chatroom in storage.
     */
    public function update(Request $request, Chatroom $chatroom): JsonResponse
    {
        $user = $this->participantUser($request);

        $chatParticipant = $chatroom->participant($user);

        if (! $chatParticipant || $chatParticipant->role !== 'admin') {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
        ]);

        $chatroom->update($request->only('name', 'description'));

        return response()->json(new ChatroomResource($chatroom), 200);
    }

    /**
     * Store a message in the chatroom.
     *
     * @response JsonResponse<array{error: string, message: string}, 400>
     */
    public function storeMessage(Request $request): JsonResponse
    {
        $user = $this->participantUser($request);

        $validated = $request->validate([
            'to_entity_type' => 'required|string|in:chatroom,chat_participant',
            'to_entity_id' => 'required|integer',
            'message' => Features::enabled(Features::files()) ? 'nullable|string|required_without_all:blocks,files' : 'nullable|string|required_without:blocks',
            'blocks' => 'nullable|array',
            'files' => Features::enabled(Features::files()) ? 'nullable|array|min:1|max:'.config('chat-options.files.max_files', 10) : 'prohibited',
            'files.*' => 'required|integer|distinct',
        ]);

        if (isset($validated['blocks'])) {
            MessageBlocks::validate($validated['blocks']);
        }

        $routeRoom = $request->route('chatroom');
        if ($routeRoom !== null) {
            $routeRoomId = $routeRoom instanceof Chatroom ? $routeRoom->getKey() : $routeRoom;

            if ($validated['to_entity_type'] !== 'chatroom' || (string) $validated['to_entity_id'] !== (string) $routeRoomId) {
                throw ValidationException::withMessages(['to_entity_id' => 'The target must match the chatroom in the URL.']);
            }
        }

        $model = $request->to_entity_type === 'chatroom'
            ? Chatroom::findOrFail($request->to_entity_id)
            : ChatParticipant::findOrFail($request->to_entity_id);

        $messageConfiguration = ['files' => $validated['files'] ?? []];
        if (isset($validated['blocks'])) {
            $messageConfiguration['blocks'] = $validated['blocks'];
        }

        try {
            $message = $user->sendMessageTo(
                recipient: $model,
                message: $validated['message'] ?? '',
                messageConfiguration: $messageConfiguration,
            );

            if (Features::enabled(Features::files())) {
                $message->load('files');
            }

            return response()->json(new MessageResource($message), 201);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to send message', 'message' => $e->getMessage()], 400);
        }
    }

    /**
     * Show a single message
     */
    public function showMessage(Request $request, int $message): MessageResource
    {
        $user = $this->participantUser($request);

        $found = ChatMessage::query()
            ->visibleTo($user)
            ->with($this->messageRelations())
            ->findOrFail($message);

        return new MessageResource($found);
    }

    public function updateMessage(Request $request, int $message): JsonResponse
    {
        $user = $this->participantUser($request);
        $found = ChatMessage::query()->visibleTo($user)->withoutTrashed()->findOrFail($message);
        abort_unless($found->chatroom->hasParticipant($user), 403);
        Gate::forUser($user)->authorize('le-chat.update-message', $found);
        $validated = $request->validate([
            'version' => 'required|integer|min:1',
            'message' => 'nullable|string|required_without:blocks',
            'blocks' => 'nullable|array',
        ]);

        if (isset($validated['blocks'])) {
            MessageBlocks::validate($validated['blocks']);
        }

        if (! $found->updateContent($validated['version'], array_intersect_key($validated, array_flip(['message', 'blocks'])))) {
            return response()->json(['error' => 'Message version conflict'], 409);
        }

        if (Features::enabled(Features::files())) {
            $found->load('files');
        }

        return response()->json(new MessageResource($found));
    }

    /**
     * @response JsonResponse<array{id: int, status: string, approvals: list<array{id: string, tool: string, arguments: array<string, mixed>, reason: string|null}>}, 200>
     */
    public function showApproval(Request $request, ChatApprovalBatch $batch): JsonResponse
    {
        $user = $this->participantUser($request);

        return response()->json(['id' => $batch->id, 'status' => $batch->status, 'approvals' => app(ApprovalBatches::class)->details($batch, $user)]);
    }

    public function decideApproval(Request $request, ChatApprovalBatch $batch): JsonResponse
    {
        $user = $this->participantUser($request);
        $validated = $request->validate([
            'idempotency_key' => 'required|string|max:255',
            'decisions' => 'required|array|min:1',
            'decisions.*.action' => ['required', 'string', Rule::in(['approve', 'reject'])],
            'decisions.*.result' => 'nullable|string|max:3000',
        ]);
        $result = app(ApprovalBatches::class)->decide($batch, $user, $validated['decisions'], $validated['idempotency_key']);

        return response()->json([
            'id' => (int) $result->getKey(),
            'status' => (string) $result->status,
            'failure_reason' => $result->failure_reason === null ? null : (string) $result->failure_reason,
        ]);
    }

    #[BodyParameter('value', type: 'string|int|float|bool|array|object|null', infer: false)]
    public function interactWithMessage(Request $request): Response
    {
        $user = $this->participantUser($request);
        $validated = $request->validate([
            'message_id' => 'required|integer',
            'block_id' => 'required|string|max:255',
            'action_id' => 'required|string|max:255',
            'value' => 'nullable',
        ]);
        if (strlen(json_encode($validated['value'] ?? null, JSON_THROW_ON_ERROR)) > 8192) {
            throw ValidationException::withMessages(['value' => 'The interaction value is too large.']);
        }
        $message = ChatMessage::query()->findOrFail($validated['message_id']);
        $message->getConnection()->transaction(function () use ($user, $validated): void {
            $message = ChatMessage::query()->visibleTo($user)->withoutTrashed()->with('approvalBatch')->lockForUpdate()->findOrFail($validated['message_id']);
            abort_unless($message->chatroom->hasParticipant($user), 403);
            Gate::forUser($user)->authorize('le-chat.interact-with-message', $message);
            $actionBlock = collect($message->blocks ?? [])->first(fn (array $block): bool => $block['type'] === 'actions' && $block['block_id'] === $validated['block_id']);
            if ($actionBlock === null || ! collect($actionBlock['elements'])->contains(fn (array $element): bool => $element['action_id'] === $validated['action_id']) || ($message->approvalBatch !== null && $validated['block_id'] === 'approval-'.$message->approvalBatch->id.'-actions')) {
                throw ValidationException::withMessages(['action_id' => 'The action is not available.']);
            }

            BlockInteracted::dispatch($message, $user, $validated['block_id'], $validated['action_id'], $validated['value'] ?? null);
        });

        return response()->noContent();
    }

    /**
     * Mark the chatroom as read.
     */
    public function markAsRead(Request $request, Chatroom $chatroom): JsonResponse
    {
        $user = $this->participantUser($request);

        $this->abortUnlessHasOrHadParticipant($chatroom, $user);

        if (! $chatroom->markAsReadBy($user)) {
            return response()->json(['error' => 'Failed to mark chatroom as read'], 400);
        }

        return response()->json(['message' => 'Chatroom marked as read'], 200);
    }

    /**
     * Resolve the authenticated chat participant or short-circuit with a 400.
     */
    private function participantUser(Request $request): ChatParticipantInterface
    {
        $user = $request->user();

        if (! ($user instanceof ChatParticipantInterface)) {
            throw new HttpResponseException(
                response()->json(['error' => 'Authenticated user is not a chat participant'], 400)
            );
        }

        return $user;
    }

    /**
     * One page of chatrooms, the latest activity first, by cursor. The page is picked on ids alone and then only its
     * chatrooms are loaded through $load: per-chatroom subqueries such as withLatestMessageFor() would otherwise run for
     * every chatroom the user is in before the page is picked.
     *
     * @param  Builder<Chatroom>  $chatrooms
     * @param  Closure(Builder<Chatroom>): Builder<Chatroom>  $load
     * @param  int|null  $perPage  chatrooms on the page, CHATROOMS_PER_PAGE if null
     * @return CursorPaginator<int, Chatroom>
     */
    protected function chatroomPage(Builder $chatrooms, Closure $load, ?int $perPage = null): CursorPaginator
    {
        $page = $chatrooms->latestActivityFirst()
            ->cursorPaginate($perPage ?? static::CHATROOMS_PER_PAGE, [$chatrooms->qualifyColumn('id'), $chatrooms->qualifyColumn('updated_at')])
            ->withQueryString();

        return $page->setCollection(
            $load(Chatroom::query()->whereKey($page->getCollection()->modelKeys()))->latestActivityFirst()->get()
        );
    }

    /**
     * The messages the user can see, in the chatroom or in all chatrooms, the newest first.
     *
     * @return Builder<ChatMessage>
     */
    protected function newestMessages(?Chatroom $chatroom, ChatParticipantInterface $user): Builder
    {
        return ChatMessage::query()
            ->when($chatroom !== null, fn (Builder $messages) => $messages->where('chatroom_id', $chatroom?->getKey()))
            ->visibleTo($user)
            ->with($this->messageRelations())
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    private function messageRelations(): array
    {
        return ['sender', 'approvalBatch', ...(Features::enabled(Features::files()) ? ['files'] : [])];
    }

    /**
     * Short-circuit with a 403 unless the user is or was in the chatroom.
     */
    private function abortUnlessHasOrHadParticipant(Chatroom $chatroom, ChatParticipantInterface $user): void
    {
        if (! $chatroom->hasOrHadParticipant($user)) {
            throw new HttpResponseException(response()->json(['error' => 'Unauthorized'], 403));
        }
    }
}
