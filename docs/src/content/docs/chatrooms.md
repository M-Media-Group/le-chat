---
title: Chatrooms
description: Documentation for managing chatrooms in Le Chat.
---

## Introduction
Le Chat allows you to create and manage chatrooms, enabling group conversations among multiple participants. This feature is essential for applications that require collaborative communication.

You don't actually need to use chatrooms to send messages, as Le Chat [automatically resolves chatrooms](/messages) when sending messages.

## Creating a Chatroom

To create a chatroom, you can use the `Chatroom` model. Here's an example of how to create a new chatroom:

```php
use Mmedia\LeChat\Models\Chatroom;

$chatroom = Chatroom::create([
    'name' => 'General Chat',
    'description' => 'A chatroom for general discussions',
    'metadata' => [
        'foo' => 'bar', // Optional metadata for the chatroom
    ],
]);
```

## Adding a Participant

You can add any model that is a [participant](/configuring-models) to a chatroom. To add participants.

```php
$chatroom->addParticipant($student);
```

Note: adding a participant that has previously been added and then removed will restore them instead, while still emitting the ParticipantCreated event.

Because of how the restoration works, it will cause the participant to see all the messages from the time they first joined to now, including those sent while they were removed.

### History defaults

New rooms copy `chat.can_see_messages_before_joined` into their own `can_see_messages_before_joined` boolean column. Set a different default for memberships created in this room:

```php
$chatroom->setCanSeeMessagesBeforeJoined(true);
$membership = $chatroom->addParticipant($student);
```

The new membership copies `true` and can read earlier messages. Existing memberships are unchanged. Re-adding or restoring a membership preserves its original setting instead of copying the room default again. See [history access](/messages#history-access-per-room-and-participant) for individual membership settings and query overrides.

### Adding Multiple Participants
You can also add multiple participants at once by passing an array of models:
```php
$chatroom->addParticipants([$teacher, $student]);
```

### Adding Participants with a Role
You can also specify a role for the participant when adding them to the chatroom. The possible roles are `admin` or `member`.

```php
$chatroom->addParticipant($teacher, 'admin');

$chatroom->addParticipant([$studentA, $studentB], 'member'); // Add multiple participants with the same role
```

### Join messages
When someone joins, Le Chat posts a system message in the chatroom:

```
Ana has joined the chat.
```

If more people join right after, Le Chat **updates that same message** instead of posting a new one:

```
Ana and Ben joined the chat.
Ana, Ben and Cara joined the chat.
Ana, Ben, Cara and 1 other joined the chat.
Ana, Ben, Cara and 17 others joined the chat.
```

So adding 20 people posts one message, not 20. You don't need to do anything, it works out of the box.

A join is added to the message when:

- it happens within 5 seconds of the previous join, and
- nobody has sent a message in between.

Otherwise the join starts a new message.

The update fires the `MessageUpdated` [event](/events), not `MessageCreated`, so people get one notification instead of one per join. In your frontend, replace the message when you receive `MessageUpdated`, the same way you show an edited message.

To build your own text (for example, to translate it), read the message's metadata:

```php
$message->metadata['participants_joined']; // ['names' => ['Ana', 'Ben', 'Cara'], 'count' => 20]
```

To change the wait or how many names are shown, see [grouping configuration](/package-configuration#grouping).

To turn join and leave messages off, see [join and leave messages configuration](/package-configuration#join-and-leave-messages).

## Removing a Participant
To remove a participant from a chatroom, you can use the `removeParticipant` method:
```php
$chatroom->removeParticipant($student);
```

### Leave messages
When someone leaves, Le Chat posts a system message in the chatroom:

```
Ana has left the chat.
```

The person who left can still see this message, so they know they left. (It is dated at the exact moment they left, and people can see messages up to the moment they left.)

Leave messages are grouped the same way as [join messages](#join-messages), with the same settings:

```
Ana and Ben left the chat.
Ana, Ben, Cara and 17 others left the chat.
```

Everyone in the group can see the message, including the people who left.

To build your own text, read `$message->metadata['participants_left']`, which looks the same as `participants_joined`.

### Removing Multiple Participants
You can also remove multiple participants at once:
```php
$chatroom->removeParticipants([$teacher, $student]);
```

### Synchronizing Participants
If you want to synchronize the participants in a chatroom, you can use the `syncParticipants` method. This will remove all participants not in the provided array and add any new participants that are not already in the chatroom.
```php
$chatroom->syncParticipants([$teacher, $student]);
```

If you want to synchronize participants with a specific role, you can pass the role as the second argument:
```php
$chatroom->syncParticipants([$teacher, $student], 'admin');
```

## Retrieve a Chatroom by Participants

### Exactly Matching Participants
You can retrieve a chatroom by its participants using the `Chatroom` model's `whereParticipants` method. This is useful when you want to find an existing chatroom for a specific set of participants.

```php
use Mmedia\LeChat\Models\Chatroom;

$chatroom = Chatroom::havingExactlyParticipants([$teacher, $student])->first();
```

This will retrieve the first chatroom that has exactly the specified participants currently in it.

If you also want to include chatrooms where some of the participants may have since left, you can pass `true` as the second argument:

```php
$chatroom = Chatroom::havingExactlyParticipants([$teacher, $student], true)->first();
```

### At Least Matching Participants
If you want to find a chatroom that has at least the specified participants, you can use the `havingParticipants` method. For example, you may want to get all the chatrooms that a participant is part of, regardless of whether there are additional participants in the chatroom:
```php
$chatrooms = Chatroom::havingParticipants([$teacher])->get();
```

This will retrieve all chatrooms that have at least the specified participants, regardless of whether there are additional participants in the chatroom.

Likewise, if you want to include chatrooms where some of the participants may have since left, you can pass `true` as the second argument:
```php
$chatrooms = Chatroom::havingParticipants([$teacher], true)->get();
```

## Checking if Participants are in a Chatroom
You can check if a participant is active in a chatroom using the `hasParticipant` method:
```php
$chatrooms = Chatroom::hasParticipant($teacher); // bool
```

This will return `true` if the specified participant is currently in the chatroom, and `false` otherwise. If you want to check if a participant was ever in the chatroom, even if they have since left, you can use the `hasOrHadParticipant` method:
```php
$chatrooms = Chatroom::hasOrHadParticipant($teacher); // bool
```

## Getting the Participant in a Chatroom
You can retrieve a specific participant in a chatroom using the `participant` method:
```php
$participant = $chatroom->participant($teacher);
```

This returns the `ChatParticipant` model for the specified participant in the chatroom. If the participant is not in the chatroom, it will return `null`. Refer to the [Chat Participant documentation](/participants) for more details on the `ChatParticipant` model.

## Showing participants to someone who left
`$chatroom->participants` lists only the people in the room now. When Ana leaves, her own chat list would show the room with no sign that she was ever in it.

To list the room's participants for a viewer, use `withParticipantsFor`:

```php
$chatrooms = Chatroom::havingParticipants([$ana], true)
    ->withParticipantsFor($ana)
    ->get();
```

Or, for a chatroom you already have:

```php
$chatroom->loadParticipantsFor($ana);
```

`$chatroom->participants` then holds everyone in the room now, plus Ana's own membership if she left. Ana's membership tells you where she stands:

| Ana's membership | Meaning |
| --- | --- |
| `deleted_at` is `null` | Ana is in the room. |
| `deleted_at` is a date | Ana left the room at that time. |
| Not in the list | Ana was never in the room. |

Other people who left are not included. Use `participantsWithTrashed` if you need everyone who was ever in the room.

## Sending Messages as a System User
If you want to send messages in a chatroom as a system user (e.g., for notifications or automated messages), you can use the `sendMessage` method on the chatroom instance.
```php
$chatroom->sendMessage('Martha joined the chat');
```

This creates a new message that is not associated with any sender, effectively treating it as a system message. The message will be stored in the database and can be retrieved like any other message, but it will not have any sender associated with it.

Sometimes you may need to add additional arguments to the `sendMessage` method, such as a specific type or additional metadata. You can do this by passing an array of options:
```php
$chatroom->sendMessage('Severe weather alert start', [
    'created_at' => now()->addDays(1),
    'metadata' => [
        'city' => 'San Francisco'
    ]
]);
```

## Sending Messages as a Participant
If you want to send a message as a specific participant, you can use the `sendMessageAs` method. This allows you to specify which participant is sending the message.
```php
$chatroom->sendMessageAs($teacher, 'Hello students'); // will send the message as the teacher
```

If you need to, you can also pass additional attributes to the message:
```php
$chatroom->sendMessageAs($teacher, 'Hello students', [
    'created_at' => now()->addDays(1) // Force the created_at attribute
]);
```

## Getting messages in a Chatroom
You can retrieve messages from a chatroom using the `messages` relationship. This will return all messages associated with the chatroom.
```php
$messages = $chatroom->messages()->get();
```

This is a regular model that references the [Message](/messages) model, so you can use all the methods available on the `Message` model to filter, sort, and manipulate the messages as needed, e.g.:
```php
$messages = $chatroom->messages()->visibleTo($teacher)->get(); // Returns messages that can be read by the teacher
```

A long conversation can hold thousands of messages, so page them, the newest first:
```php
$messages = $chatroom->messages()
    ->visibleTo($teacher)
    ->orderByDesc('created_at')
    ->orderByDesc('id')
    ->cursorPaginate(50);
```

The `chat_messages` index on `chatroom_id` and `created_at` serves this order.

## Getting the latest message in a Chatroom

You can retrieve the latest message in a chatroom using the `latestMessage` relationship:
```php
$latestMessage = $chatroom->latestMessage;
```

This will return the latest message sent in the chatroom, regardless of which participant sent it and who can see it.

If you need the latest message visible to a specific participant, you can use the `withLatestMessageFor` scope:
```php
$chatroom = \Mmedia\LeChat\Models\Chatroom::withLatestMessageFor($teacher)->find($chatroomId);

$latestVisibleMessage = $chatroom->latestMessage; // now only the latest message visible to the participant
```

## Listing a participant's chatrooms
To list the chatrooms a participant is in, the most recently active first, use the `havingParticipants` and `latestActivityFirst` scopes, and page the result:
```php
use Mmedia\LeChat\Models\Chatroom;

$chatrooms = Chatroom::havingParticipants([$teacher])
    ->latestActivityFirst()
    ->cursorPaginate(25);
```

Sending a message in a chatroom moves its `updated_at` forward, so `latestActivityFirst()` puts the chatroom with the newest message or change first. To list the chatrooms the participant left too, or only those, use `ofParticipant` instead of `havingParticipants`:
```php
Chatroom::ofParticipant($teacher);                  // the chatrooms they are in or left
Chatroom::ofParticipant($teacher, archived: true);  // only the chatrooms they left
Chatroom::ofParticipant($teacher, archived: false); // only the chatrooms they are in
```

Before version 0.9, sending a message did not move `updated_at`. When you upgrade, publish the migrations again and run them: `13_set_chatroom_activity_from_messages` sets `updated_at` to the newest message for each chatroom with a message in the last 90 days.

### Searching chatrooms
The `search` scope keeps the chatrooms whose name, or whose current participant's `display_name`, contains the given text. Letter case and accents don't matter on MySQL and MariaDB's default collations:
```php
$chatrooms = Chatroom::havingParticipants([$teacher])
    ->search('anna')
    ->latestActivityFirst()
    ->cursorPaginate(25);
```

If your participants' names live on your own model, for example `users.name`, pass a function that adds them with `orWhere`. It receives the query on each chatroom's participants, already matching `display_name`:
```php
$chatrooms = Chatroom::havingParticipants([$teacher])
    ->search('anna', fn ($participants) => $participants->orWhere(fn ($users) => $users
        ->where('participant_type', (new User)->getMorphClass())
        ->whereIn('participant_id', User::query()->where('name', 'like', '%anna%')->select('id'))))
    ->latestActivityFirst()
    ->cursorPaginate(25);
```

Each search reads the participants of every chatroom the participant is in: about one and a half seconds for someone in 65,000 chatrooms on MariaDB on a laptop. Wait until the person stops typing before you send it.

### Loading the latest message and unread count for a page
`withLatestMessageFor` and `withUnreadMessagesCountFor` add a subquery for each chatroom. Combined with `latestActivityFirst()` in one query, the database runs them for every chatroom the participant is in before it picks the page, which gets slow for someone in thousands of chatrooms. Pick the page first, then load only its chatrooms:
```php
$page = Chatroom::havingParticipants([$teacher])
    ->latestActivityFirst()
    ->cursorPaginate(25, ['id', 'updated_at']);

$page->setCollection(Chatroom::query()
    ->whereKey($page->getCollection()->modelKeys())
    ->withLatestMessageFor($teacher)
    ->withUnreadMessagesCountFor($teacher)
    ->latestActivityFirst()
    ->get());
```

The package's [`GET /api/chatrooms` route](/routing#get-apichatrooms) works this way. If you [extend its controller](/routing#configuration), its `chatroomPage()` method does the same for your own query: pass the chatrooms to list, and a function that adds what each chatroom on the page should load. It orders the chatrooms with `latestActivityFirst()` itself. A third argument changes the page size from 25:
```php
use Mmedia\LeChat\Http\Controllers\ChatroomController as LeChatController;

class ChatroomController extends LeChatController
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();

        $page = $this->chatroomPage(
            Chatroom::havingParticipants([$user], true),
            fn ($chatrooms) => $chatrooms->with('participants')->withLatestMessageFor($user),
        );

        return MyChatroomResource::collection($page);
    }
}
```

## Marking chatrooms as read
You can mark messages as read by calling the `markAsReadBy` method on the `Chatroom` model:

```php
$chatroom->markAsReadBy($participant);
```

This will mark the given message, and all previous messages in the chatroom, as read for the specified participant.

If you want to mark the user as read up until a specific time, you can pass a second argument to the `markAsReadBy` method:
```php
$chatroom->markAsReadBy($participant, now());
```

Or, you can even read up to a certain message:
```php
$chatroom->markAsReadBy($participant, $message);
```

If the person has already read past the message, this will not change anything.