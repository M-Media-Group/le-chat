# Changelog

All notable changes to `le-chat` will be documented in this file.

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
