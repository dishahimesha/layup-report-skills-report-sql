---
name: report-sql
description: Use when the user runs /report-sql <report-key>, or asks for the SQL a layup-reports report builds, or wants to run a report's query by hand with chosen filters. Shows the full compiled SQL for the report's default screen, asks which filter columns to add, builds the SQL for those filters, and runs it read-only on playground. Never writes a row.
argument-hint: "<report-key>"
---

# /report-sql: the SQL one report builds, with filters you choose

The argument is a report key from `AppServiceProvider::REPORT_DEFINITIONS`, e.g.
`/report-sql user-report`. The SQL is not written by hand: `scripts/report-sql.php` runs the report
through the real pipeline (definition, request parser with defaults, `ReportSqlCompiler`) and writes
the compiled statement with its bindings filled in, so the SQL is exactly what the engine would run.

It works only inside a **layup-reports** checkout. If the current project is not layup-reports, say
so and stop.

This is **read-only**: the script writes no row, and the SQL you run is a `SELECT`. Do not edit any
file in the checkout, start a server, or run `report:verify-api`.

## The flow, one step at a time

### Step 1. Show the report's SQL with every column, and the filter choices

1. No argument: ask for the report key and nothing else.
2. Run the script from the layup-reports root (Git Bash). Write the SQL into this session's scratchpad:

   ```bash
   "C:/wamp64/bin/php/php8.4.15/php.exe" "<skill dir>/scripts/report-sql.php" \
       <report-key> --out="<scratchpad>/<report-key>-default.sql"
   ```

   - `<skill dir>` is this skill's base directory as Claude Code reports it when the skill loads
     (`.claude/skills/report-sql` for a project install, `~/.claude/skills/report-sql` for a global one).
   - PHP 8.4 is required. If the WAMP path differs on this machine, use that binary.
   - `--tenant=<name>` reads another tenant in `TENANT_DATABASES`; the default is `playground`.
   - An unknown key exits 1 and prints the near matches. Ask which one was meant.
3. Read the script's output. It prints the columns, the filters applied (none, on a default run),
   the matching row count, and a table of **every filterable column**: key, label, type, operators
   and the values it accepts.
4. Show the user the full SQL. Read the written file and put it in a ```sql block. Explain in one or
   two lines what the statement does: its base table, joins, WHERE, ORDER BY and the LIMIT.
5. Then ask which columns to filter on, with what values, in one question. Give the choices as the
   filter keys from the table, for example: "Which filters do you want? Name the column key, the
   operator and the value, for example `username contains admin` or `users_userLevel in 1`."
   Do not add filters yourself.

**A report that refuses an unfiltered run** (its output says "cannot be run without a filter on: ..."):
it is a drill-down or a day-based report. Say that, and ask for the one filter it needs, with the
value. Its filter template is at `GET /report/<key>/context-filter`, and the script's own refusal
names the column.

### Step 2. Build the SQL for the chosen filters

1. Turn the user's answer into a request body and write it to the scratchpad as a JSON file. The
   shape is the same one `POST /{tenant}/v1/report/<key>/data` takes:

   ```json
   {"filters": [{"column": "username", "operator": "contains", "value": "admin"}],
    "columns": ["username", "user_username", "users_userLevel"],
    "sort_order": [{"column": "username", "direction": "asc"}]}
   ```

   - `filters` is a list. Each filter names a column key from the table, an operator the table lists
     for that column, and a value of the right kind (a list for `in`, two values for `between`,
     no value for `is_null`).
   - By default the SQL selects **every column the report offers** (all selectable columns, in the
     report's order), so the user sees the whole report. Add `columns` only when the user
     names particular columns. To select the screen's default columns instead, pass
     `--default-columns` to the script.
   - Use the operators and values exactly as the table gives them. An enum takes its stored value
     (`0`, `1`, `2`), not its label.
2. Run the script with the body and an output file:

   ```bash
   "C:/wamp64/bin/php/php8.4.15/php.exe" "<skill dir>/scripts/report-sql.php" \
       <report-key> --body="<scratchpad>/<report-key>-body.json" \
       --out="<scratchpad>/<report-key>-filtered.sql"
   ```

   - The script refuses a body it cannot parse, with the reason (an unknown column, an operator the
     column does not accept, a value of the wrong type). Fix the body and rerun. Do not guess a
     different column.
   - It prints a **Warnings** section when the engine drops or changes something; show those lines.
   - It prints the matching row count across all pages. Show it.
   - Add `--all-rows` only when the user asks for every row. The default keeps the first page, the
     same rows the screen shows.
3. Read the written file back and check it is one `SELECT` ending in `;`. Show the SQL in a ```sql
   block.

### Step 3. Run it, read-only

Run the file in the mysql client on the tenant database (the tenant name is the database name):

```bash
"C:/wamp64/bin/mysql/mysql8.4.7/bin/mysql.exe" -u root --protocol=TCP -h 127.0.0.1 playground -t < "<scratchpad>/<report-key>-filtered.sql"
```

- Use `-t` for a table. The first page is at most 50 rows, so the output is short. With `--all-rows`,
  pipe through `| head -n 60` and say how many rows there are in total.
- Compare the row count of the result with the "Matching rows" figure from Step 2. They must agree.
  If they differ, say so and do not report either as the answer until you know why.
- Report the result in a short table or the first rows, and say which tenant and which body you ran.

## What the SQL is, and what it is not

Say these three things in the answer, once, where they matter:

- **Root caller, no saved layout, no row scope.** The script runs the report as an administrator with
  no saved layout would see it. A scoped role template sees a subset, because the engine adds a row
  predicate for it. Name this when the report has a row scope.
- **Default filters apply unless the body sends its own `filters`.** A body that sends any `filters`
  list replaces the report's default filters entirely, which is how the engine behaves on `/data`.
- **The engine can run more than one statement.** The live screen runs a count, then the row keys,
  then the rows, and a report that expands children (course report, non-consolidated) runs a child
  statement too. The file is the single statement that returns the same rows. If the user asks
  about the engine's split, say so and do not invent the other statements.

## What to avoid

| Mistake | Instead |
|---|---|
| Writing the SQL by hand from the report's docblocks | Run the script; it compiles the real statement |
| Adding a filter the user did not ask for | Ask (Step 1, last line), then build exactly what they chose |
| Running the SQL without the row count check | Compare it with the "Matching rows" figure |
| Sending `filters` for a report whose defaults the user wanted kept | Say that a `filters` list replaces the defaults, and ask |
| Passing an enum label where the stored value goes | Use `0`, `1`, `2`, from the catalogue's value list |
| Editing the script to make a body work | Report the refusal; the script is read-only and shared |

## Changing this skill

The source is the `layup-report-skills-report-sql` repository (`skills/report-sql/`). Edit it there and
test it from a layup-reports checkout. An edit made only to an installed copy under `.claude/skills/`
is overwritten by the next update.
