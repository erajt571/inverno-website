# Git workflow

On each new clone, install [Gitleaks](https://github.com/gitleaks/gitleaks) and run `git config --local core.hooksPath .githooks`. The hook scans staged changes and blocks commits when the scanner finds a match or cannot run. Staged review is still necessary for sensitive information that detection rules can miss.

1. Begin from an up-to-date `main` using `git switch main` and `git pull --ff-only`.
2. Create a short-lived branch with `git switch -c codex/<topic>` and keep each change focused.
3. Run the checks relevant to the change. Review `git status --short`, stage specific files, and read `git diff --cached` before committing. Use `git check-ignore -v -- <path>` to verify that a sensitive local path is ignored. Use dummy values in example files.
4. Push the branch with `git push -u origin HEAD` and open a pull request. Include the outcome, checks run, and any open questions. Use the pull request for review and merge approved work into `main`.
5. For independent ChatGPT audits, authorize this repository in the GitHub plugin and give the audit chat the pull request or commit SHA to review. Record agreed findings in an issue, pull request, or the project notes.

Use an OS credential manager for GitHub authentication. Keep secret values and sensitive business data outside the repository. Git ignore rules apply to untracked files, so staged review matters even with ignore rules in place. If a secret is exposed, revoke or rotate it immediately and assess whether the repository history needs cleanup.
