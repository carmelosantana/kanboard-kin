# Changelog

## 0.2.0 — 2026-12-19

- Agents can list who is due, look up, add and update your own contacts and log a conversation over MCP with `kin_read` and `kin_write`. Needs McpServer 0.7.0.
- A second request that repeats installation now skips existing tables and indexes.

## 0.1.0 — 2026-12-13

- Add a private address book with birthdays, annual dates and weekly reach-out intervals.
- Log a call from the due list or record dated conversations and private notes with a custom next date.
- Preview and create a native project task with an editable title.
- Expose due contacts through the personal, read-only `getMyFollowUps` method.
- Undo a quick call straight from the list. A double tap logs once.
- Keep typed contacts and notes, with a message at each field, when a save is rejected or the contact changed in another tab.
- Backfilled interactions never pull the next follow-up earlier. Names sort the same on SQLite, MariaDB and PostgreSQL. Invalid UTF-8 is rejected.
- Show the destination column in the task preview.
