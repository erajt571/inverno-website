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

The helper displays one pinned commit and the three document blobs. It leaves the active branch, index, and working files untouched. Record the context commit for the task.

Prepare a short, dated Markdown entry under the ignored local-only directory. Include the outcome, evidence, blockers, and unpushed work as applicable. Review the text for sensitive information, then publish it with:

    .\scripts\Sync-InvernoContext.ps1 -Publish -Revision <context-commit> -EntryFile .\local-only\status.md

Publishing uses a temporary detached worktree and the repository's Gitleaks pre-commit hook. It appends to the latest development.md and makes up to three push attempts when concurrent fast-forward updates leave planning and the protocol unchanged. If either document changed, read the new snapshot and update the entry before retrying. If publishing fails, keep the entry and report the failure. If GitHub is unavailable, report the freshness limitation and pause scope-sensitive work.

The helper is on demand. GitHub connector writes bypass local hooks, so review content before writing from the connector. GitHub branch rules and connector permissions are separate from this workflow.
