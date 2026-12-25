# Hosting requirements for Rabbie

What Inverno needs on one shared cPanel account. Everything else in a standard plan is fine as it is. FFmpeg, root access, a VPS, Supervisor, Docker, Redis, Composer, Node, `proc_open` and `exec` are **not** needed.

## Please confirm (required)

| # | Requirement | Exact value |
|---|---|---|
| 1 | PHP for the website **and** the command line | 8.4.28 or a later 8.4, with `curl dom exif fileinfo gd (JPEG, PNG, WebP) intl mbstring opcache pdo_mysql sodium xml` |
| 2 | PHP limits | `memory_limit` 128M or more; `post_max_size` 16M (we set it in `.user.ini`, so user settings must be allowed) |
| 3 | PHP functions that must stay enabled | `disk_free_space disk_total_space flock fsync curl_exec gethostbynamel` |
| 4 | MariaDB | **11.4 LTS** (11.4.14 confirmed on host). Not MySQL, not MariaDB 10.x |
| 5 | MariaDB trigger creation | We create triggers. The account's users can be granted `TRIGGER`, and if the binary log is on, the server has `log_bin_trust_function_creators=ON` |
| 6 | Three database users on one database, each with its own privileges | Standard cPanel |
| 7 | Document root | `getinverno.com` and `studio.getinverno.com` can both use `~/inverno/current/public`, outside `public_html`, where `current` is a symbolic link owned by the account |
| 8 | Cron | One entry, every 5 minutes. A run may last up to 2 hours during a backup (normally minutes) |
| 9 | Command line | SSH or cPanel Terminal |
| 10 | Outbound HTTPS | To `*.r2.cloudflarestorage.com`, port 443, for uploads of up to 5 GB |
| 11 | Firewall (ModSecurity) | Studio may receive `video/mp4` and image request bodies of 8 MB |
| 12 | TLS | AutoSSL for the three names |

## Please tell us (we cannot see these)

- Disk space and inode limit of the plan. We need room for the photos and films plus three backups of them.
- Memory, CPU, entry-process and MariaDB connection limits per account.
- The full path of the PHP 8.4 command line program.

## We check these ourselves on the account

`php artisan ops:probe` reads items 1–5, free space and connection limits without changing anything. The [runbook](deployment.md#9-verify) covers the rest. Until those checks run on the real account, none of this is confirmed.
