# Dependabot automerge

Dependabot opens one grouped pull request per ecosystem per week (composer, npm, github-actions),
and only proposes a version once it has been public for 7 days. Security updates arrive straight
away as their own PRs (they are not part of the weekly groups and ignore the 7-day wait).

`.github/workflows/dependabot-merge.yml` merges a Dependabot PR only if **all** of these hold:

1. The repository's CI run (`Tests`) finished successfully, and every check run and commit
   status on the PR head commit is success, skipped or neutral.
2. `dependabot/fetch-metadata` reports `semver-patch` or `semver-minor` for every dependency in
   the group (a 0.x minor counts as major). One major in a group blocks the whole group.
3. No dependency is on the needs-a-person list, `.github/dependabot-merge/needs-person.txt`
   (the one place to edit it): payment, auth, JWT, OAuth and WebAuthn packages, Passport,
   Socialite, Cashier, Stripe, Saloon, and `laravel/framework`.
4. The PR changes only dependency files: `composer.json`, `composer.lock`, `package.json`,
   `package-lock.json` at the repository root, and `.github/workflows` files only for a
   github-actions update.
5. The head commit is still the one that was checked (`gh pr merge --match-head-commit`).

When any rule fails for good, the PR gets the `needs-person` label and one comment with the
reason. A PR that is only waiting (checks still running, outside the window) is left alone and
retried by the hourly sweep.

The gate is `.github/dependabot-merge/decide.sh`, a pure function of fetched data. Dry run, no
network, no tokens: `bash .github/dependabot-merge/test.sh`.

## Stop it

Set the repository variable `DEPENDABOT_AUTOMERGE` to `off` (Settings > Secrets and variables >
Actions > Variables). Both jobs then skip. Remove the variable or set any other value to resume.

GitHub's own auto-merge setting is not used and stays off: this plan has no branch protection,
so the safety gate is the workflow itself.
