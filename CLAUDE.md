@AGENTS.md

## Claude Code notes

These notes add to AGENTS.md. AGENTS.md wins if anything here conflicts with it.

- The Laravel app lives in `skeleton/`. Run PHP, Composer and Artisan commands from there, for example `cd skeleton && php artisan test`.
- Before any task, read the current phase in `MASTERPLAN.md` and the decision files it lists.
- Start every task in plan mode. Show the plan and wait for approval before editing files.
- Never read, print or edit any `.env` file. Ask the human for a config value if you need one.
- Development runs on Windows; production runs on Ubuntu. Write code that works on both: forward slashes in paths, no Windows-only commands in project scripts, LF line endings.
- Never commit or push. The human reviews and commits.
- Create and change files only with the Edit and Write tools, never through shell scripts.
- Never change AGENTS.md, CLAUDE.md, MASTERPLAN.md, decision files or `.claude/` settings. Propose changes in your report instead.
- Ask before any network access other than Composer installing approved packages.
- End every task with a list of every file you created, changed or deleted.
- Development data is fake. Never ask for, paste or generate real patient data.