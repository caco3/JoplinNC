# Translations

`<lang>.json` is the source of each translation (Nextcloud's format: `translations` and `pluralForm`);
`<lang>.js` is generated from it for the browser.

- Add or change strings in `<lang>.json`, then run `node tools/l10n.mjs`: it writes the `.js` files and
  lists strings of the UI that a language does not translate yet. `npm test` fails while a language misses
  a string, changes a placeholder (`{name}`) or has a stale `.js` file.
- Plural forms use the key `_<singular>_::_<plural>_` with a list of forms.
- Error messages of the server are translated too (`TranslateErrorsMiddleware`): their English text is
  the key. Messages with variable parts stay in English.
- German: `de` uses "du", `de_DE` uses "Sie"; Swiss spelling ("ss", no "ß") and «» quotes.
- `en_GB.json` is empty on purpose: without it, Nextcloud shows a user set to British English the
  language of their browser instead of English.
