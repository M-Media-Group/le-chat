# Changelog

All notable changes to `le-chat` will be documented in this file.

## 0.9.1 - 2026-12-19

- `GET /chatrooms?archived=true` lists only the chatrooms the user left, `archived=false` only those they are in. It replaces 0.9.0's `include_archived`, released earlier the same day. Without `archived` the list holds both, as before.
- New `Chatroom::ofParticipant($participant, archived: ?bool)` scope.

## 0.9.0 - 2026-12-19

- **Breaking:** `GET /chatrooms` returns 25 chatrooms at a time, the most recently active first, by cursor: send `meta.next_cursor` back as `cursor` for the next page. It used to return every chatroom at once.
- **Breaking:** `GET /chatrooms/{chatroom}` includes only the newest 50 messages the user can see, oldest first. Page through older ones with the new `GET /messages?chatroom_id=`, which lists 50 at a time, the newest first, by cursor.
- `GET /chatrooms?search=` finds chatrooms by name or by a participant's `display_name`.
- `GET /chatrooms?include_archived=0` leaves out the chatrooms the user left.
- `GET /messages?search=` finds the messages that contain every word, in one chatroom or in all of the user's, and adds their `chatrooms`. On MySQL and MariaDB it uses a new `FULLTEXT` index and stops after `chat.search_time_limit` seconds (2 by default) with a 422. It answers 422 when messages are encrypted at rest.
- Sending a message moves its chatroom's `updated_at` forward. New `latestActivityFirst()` and `search()` scopes on `Chatroom`, `search()` on `ChatMessage`, and `chatroomPage()` on the controller, for apps that extend it.
- **Upgrade:** publish and run the new migrations. `13_set_chatroom_activity_from_messages` sets `updated_at` to the newest message for chatrooms with a message in the last 90 days. `14_add_search_index_to_chat_messages_table` adds the `FULLTEXT` index on MySQL and MariaDB; it rebuilds `chat_messages`, and no message can be written while it runs, so run it at a quiet time.

## 0.8.1 - 2026-12-15

- Fixes `NewMessage` web pushes failing for long messages: a message that does not fit web push's 4078-byte payload is shortened and ends with `…`.
- Development: tests run with `laravel-notification-channels/webpush`.

## 0.8.0 - 2026-12-05

- Supports Laravel 13 and PHP 8.6.
- Requires Laravel 12 or 13: Laravel 10 and 11 are no longer supported.
- Development: Pest 4 or 5, Testbench 10 or 11.

## v0.3.6 - 2026-02-16

**Full Changelog**: https://github.com/M-Media-Group/le-chat/compare/v0.3.5...v0.3.6

## v0.3.5 - 2026-02-16

**Full Changelog**: https://github.com/M-Media-Group/le-chat/compare/v0.3.4...v0.3.5

## v0.3.4 - 2026-02-16

**Full Changelog**: https://github.com/M-Media-Group/le-chat/compare/v0.3.3...v0.3.4

## v0.1.0 - 2025-07-22

First publish!
