# Contributing

Bug reports, ideas and pull requests are welcome. Report a security problem [in private](SECURITY.md) instead.

Open an issue before you start on something large, so you don't build something that won't be merged.

## Set up

Follow [Try it on your computer](README.md#try-it-on-your-computer). `php artisan db:seed` adds demo cards.

## Make a change

- Keep a pull request to one change, and say why it is needed.
- Add a test that fails without your change.
- Add a screenshot in light and dark if it can be seen.
- Follow the conventions in [CLAUDE.md](CLAUDE.md). They are for people as much as for agents. A change to who can do what also belongs in [docs/security.md](docs/security.md).
- Add a line to [CHANGELOG.md](CHANGELOG.md) under "Unreleased" if people who run Tarmac will notice the change.
- Leave out real names, domains and addresses. Use `example.com`.

Run the main checks:

```bash
vendor/bin/pint --test
composer analyse
composer test
npm run build
```

CI also scans for secrets and vulnerable packages, and runs the tests on MySQL 8. [CLAUDE.md](CLAUDE.md#commands) says how to do that yourself.

## Licence

Tarmac uses the [MIT License](LICENSE.md). By opening a pull request, you confirm that you wrote the change or are allowed to submit it, and that it may be used under that licence. You keep the copyright on what you wrote.
