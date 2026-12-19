# ndoams releases

Every deploy is a version: `VERSION` holds the number, this file says what it changes, and `scripts/deploy.sh`
tags it `v<version>` in git once it is live. To put an older version back:

    scripts/deploy.sh --rollback-to v1.0.0

That is a full deploy of that version's code: a database and code backup first (`/root/backups/ndoams-<stamp>`),
then the same checks. Code goes back; the database stays as it is (migrations are not undone). Where a version's
notes say **DB restore needed to roll back past it**, restore the database from the backup named in
`/home/ndoams.sharet.africa/releases/VERSIONS.log` on the server.

## v1.0.0 (19 Dec 2026, baseline)
Everything live since 17 Dec 2026: `main` at 2397495 (staff two-step sign-in, phpinfo file removed, sign-in page
build fix). Before this there was no deploy script; the last deploy was by hand.
