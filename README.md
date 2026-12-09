# layup-report-skills-report-sql

Claude Code skill for the **layup-reports** service.

| Skill | Command | What it does |
|---|---|---|
| `report-sql` | `/report-sql <report-key>` | Shows the full SQL one report builds for its default screen, asks which filter columns to add, builds the SQL for those filters, and runs it read-only on the `playground` tenant. |

## Install

Run this from the root of your **layup-reports** checkout. The skill only works inside that
repository. Once this repository is pushed:

```bash
npx skills@latest add <owner>/layup-report-skills-report-sql -a claude-code
```

To try it without installing, copy `skills/report-sql/` into `.claude/skills/report-sql/` in the
checkout.

Restart Claude Code, or open a new session, and type `/report-sql user-report`.

### Requirements

- Node.js 22.20 or later, for `npx skills`.
- The layup-reports development setup: PHP 8.4 and the MySQL 8 instance with the `playground`
  tenant, which must be listed in your local `TENANT_DATABASES`.
  The skill uses the team's WAMP paths (`C:/wamp64/bin/php/php8.4.15/php.exe` and
  `C:/wamp64/bin/mysql/mysql8.4.7/bin/mysql.exe`); on a different setup Claude uses your own binaries.

## Layout

```
skills/
  report-sql/
    SKILL.md                 the instructions Claude Code follows
    scripts/report-sql.php   read-only: runs one report through the real parser and compiler
                             and writes its SQL with the bindings filled in
```

`report-sql.php` can also be run on its own, from inside a layup-reports checkout:

```powershell
& "C:/wamp64/bin/php/php8.4.15/php.exe" .claude/skills/report-sql/scripts/report-sql.php user-report --out=user-report.sql
```

Options: `--body=<file.json>` for a request body with filters, `--all-rows` to drop the page LIMIT,
`--no-count` to skip the matching-row count, `--tenant=<name>`.

## Changing the skill

Edit it here, test it from a layup-reports checkout, and push. Teammates pick the change up with
`npx skills update`. An edit made only to an installed copy is overwritten by the next update.
