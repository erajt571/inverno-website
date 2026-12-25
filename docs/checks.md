# P1 review and checks

Use Linux containers with Docker Compose v2. Run from the repository root. The image pins PHP 8.4.28, Composer 2.11.3, Node 24.24.0 and npm 11.21.3 by digest. MariaDB 11.4 LTS is separate, temporary, network internal to Compose with no published ports. Only the application and check scripts are mounted. The test name and dummy login are intentionally fixed. Never place live files or configuration here.

```sh
docker compose run --rm --build check
BASE=origin/main sh dev/secrets.sh
docker compose down -v
```

On Windows use PowerShell for Compose and Git Bash with MSYS_NO_PATHCONV=1 for the scanner. Set BASE to the reviewed base for a stacked PR. Keep the staged Gitleaks hook enabled. The scanner checks the committed PR range. The synthetic stdin probe must return 42. A separate disposable PHPUnit assertion must fail with exit 1 and a failure summary. The real suite must pass. Scanner or runner outages fail the job. These controls use no real credentials.

The first PR sets this convention and pins runtime, test and build dependencies. Every application PR extends the same job. Review the manifest, both locks, exact head and CI evidence before manual promotion. Never merge on an unchecked head or after a dependency audit failure. Rebuild on supported patch updates and rerun integration tests. Branch rules are unavailable on this plan. No push workflow, automatic merge, deploy credentials or context/live promotion.

`sh dev/shared-host/run.sh <commit>` rehearses the deployment runbook on a simulated shared host after `sh dev/release.sh <commit>`. It is a local check, not part of CI.

After installing dependencies, rerun the application suite using `docker compose run --rm check sh /checks/test.sh`. This injects an ephemeral key, rebuilds assets and cycles the last migration batch in the test database. See [the audit handoff](p1-audit.md) for the browser check. Tests may create and roll back their own tables only in the synthetic DB. Shut down the project to discard fixtures. The volume cleanup command also removes reinstallable dependencies. Keep private creative files under local-only as described in [the manifest](creative-manifest.md).
