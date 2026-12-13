# Git workflow

On each new clone, install [Gitleaks](https://github.com/gitleaks/gitleaks) and run `git config --local core.hooksPath .githooks`. The hook scans staged changes and blocks commits when the scanner finds a match or cannot run. Staged review is still necessary for sensitive information that detection rules can miss.

1. Begin from an up-to-date `main` using `git switch main` and `git pull --ff-only`.
2. Create a short-lived branch with `git switch -c codex/<topic>` and keep each change focused.
3. Run the checks relevant to the change. Review `git status --short`, stage specific files, and read `git diff --cached` before committing. Use `git check-ignore -v -- <path>` to verify that a sensitive local path is ignored. Use dummy values in example files.
4. Push the branch with `git push -u origin HEAD` and open a pull request. Include the outcome, checks run, and any open questions. Use the pull request for review and merge approved work into `main`.
5. For independent ChatGPT audits, authorize this repository in the GitHub plugin and give the audit chat the pull request or commit SHA to review. Record agreed findings in an issue, pull request, or the project notes.

Use an OS credential manager for GitHub authentication. Keep secret values and sensitive business data outside the repository. Git ignore rules apply to untracked files, so staged review matters even with ignore rules in place. If a secret is exposed, revoke or rotate it immediately and assess whether the repository history needs cleanup.

## Live context

Keep context/live as a permanent documentation branch. Use ordinary fast-forward updates. Keep the branch out of merge, deletion, and deployment workflows. ChatGPT owns planning.md and must use the current file SHA for a conditional API write. If GitHub reports a conflict, fetch the latest content and reconcile. Codex owns development.md. Coordinate protocol changes and review them before treating them as operating instructions.

From a reviewed checkout, read the latest live snapshot with:

    .\scripts\Sync-InvernoContext.ps1

Record the pinned commit and all seven blob IDs. Read these exact regular files under `docs/context/` together.

- `protocol.md`, `planning.md`, `development.md`
- `studio-specification.md`, `technical-architecture.md`, `integrated-preproduction-audit.md`, `build-baseline.md`

The helper uses Git's `fetch --porcelain` output to pin one remote snapshot. It checks ancestry against the reviewed seed and the previous tracking tip, permits changes only at the seven exact paths and leaves the active branch, index and working files untouched. On missing files, unexpected history or a failed fetch, stop and investigate. Do not reset the tracking ref or substitute a cached snapshot.

Prepare a short, dated Markdown entry under the ignored local-only directory. Include the outcome, evidence, blockers, and unpushed work as applicable. Review the text for sensitive information, then publish it with:

    .\scripts\Sync-InvernoContext.ps1 -Publish -Revision <context-commit> -EntryFile .\local-only\status.md

Publishing validates the consumed commit against the same seed and complete file set. Each attempt checks its ancestry and the intervening history of all six files other than development.md. If any changed, read the new snapshot and reconcile the entry before retrying. Never substitute a newer revision without reading it.

The helper appends only to the latest development.md in a temporary detached worktree. It checks the staged diff, requires the Gitleaks pre-commit hook and verifies that the commit has the validated tip as its sole parent and changes only development.md. A temporary pre-push hook checks the advertised branch and old commit against that tip before passing the update to any existing pre-push hook. The ordinary push leaves a rewound or deleted branch untouched. Concurrent development-only updates permit up to three attempts in total.

A fresh fetch confirms publication by commit ancestry. If the helper confirms publication and warns that another context document changed, reread the live snapshot before continuing. Do not submit that entry again. If publication fails, keep the entry and report the failure. After an ambiguous push, check the remote history for the entry before resubmitting. If GitHub is unavailable, report the freshness limitation and pause scope-sensitive work.

The helper is on demand. GitHub connector writes bypass local hooks, so review content before writing from the connector. GitHub branch rules and connector permissions are separate from this workflow.

### Checking helper changes

Run `pwsh -NoProfile -File .\scripts\Test-InvernoContext.ps1` with PowerShell 7, Git supporting `fetch --porcelain` and `hook run --to-stdin`, and Gitleaks on PATH. The suite creates a disposable client and local bare remote, substituting a synthetic seed in a temporary helper copy. Use the normal read command for the live smoke test. Keep synthetic entries off the live branch.

### Proposed shared protocol amendment for coordinated review

Update the live protocol's reading and publishing sections to name the seven files above, require one pinned revision and its blob IDs, and require a fresh review when any file except development.md changes. Keep existing ownership and authorization boundaries. The proposal does not change the live protocol.
