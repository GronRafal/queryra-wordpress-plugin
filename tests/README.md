# Tests

Plain PHP. No PHPUnit, no WordPress test suite, no database.

```bash
tests/run.sh
```

Each file runs in its own PHP process and exercises one class against the
stubs in `bootstrap.php`. The point is that any change in this release can be
checked in a shell in under a second, long before there is an environment to
deploy to.

**These tests do not replace the test environment.** Anything that needs a real
WordPress — cron actually firing, `has_password` and `tax_query` against the
database, admin notices rendering, multisite, themes — is verified on the WP 7
environment and tracked as its own point in the release plan.

Naming: `test-point-<nr>-<subject>.php`, where `<nr>` is the point in
`PLAN_WYDANIE_WTYCZKI_2026-11-23.md` that the test was written for.

This folder is **not** part of the plugin package. The WordPress.org build is a
copy of a fixed file list into SVN, so `tests/` is never included; `.distignore`
records the same exclusion for any tooling that builds an archive instead.
