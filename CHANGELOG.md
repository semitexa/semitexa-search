# Changelog

Changes to `semitexa/search` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

It begins after 2026.12.30.0435; what earlier releases changed is in their tags and pull requests.

## 2026.12.31.0130 — 2026-12-31

### Fixed
- On SQLite a search did not find a word written in another case unless it was in Latin letters: `музей` missed `Музей`. Hits sorted by a text field put Є, І, Ї and Ґ outside the alphabet. Both answer as on MySQL now, so a search for `г` also finds `ґ`, and `e` finds `é`. A field is sorted so when the index's model says its column is text, or, where the model does not describe it, when its type is not `Number` or `Date`; the model's key, `id` and `uuid` are sorted as before. **Check** long lists on SQLite sorted by a text field: the index no longer gives their order. A query of more than 10,000 characters is refused there with a `SearchBackendException` when it meets a text as long. A `TableSearchQuery` made by hand takes the text columns as its last argument, and without them sorts by bytes there. A pattern such a query is given is escaped with a backslash now, unless you hand it an `ESCAPE` clause.
