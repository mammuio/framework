# AGENTS.md — Mammu Agent Operating Manual

This document is the single source of truth for every AI agent and contributor working on **Mammu**. Read this file completely before making any changes.

## 1. Project Vision & Current Priorities

- **Mammu** is a modular open-source PHP framework and ecosystem extracted, standardized, and evolved from the legacy PSF (Porglin System Framework) located in `.old/`.
- **First Consumer**: **PortalPass** will migrate immediately once the initial functional version (`0.1.0`) is ready.
- **Immediate Priority**: Deliver an independent, standardized, functional port of the existing PSF capabilities so PortalPass can migrate quickly. **Do not delay v0.1.0 for unimplemented future modules.**
- **Execution Order**:
  1. Standards & tooling (`CP-00`)
  2. Audit & dependency map of `.old/` (`CP-01`)
  3. Foundation: bootstrap, config, container, error handling (`CP-02`)
  4. Core HTTP, routing, controllers, middleware, DB, models, auth (`CP-03`)
  5. Existing modules: migrations, realtime, observability, runtime/FrankenPHP, queue, scheduler (`CP-04`)
  6. CLI & skeleton (`CP-05`)
  7. Compatibility, worker isolation & quality validation (`CP-06`)
  8. PortalPass readiness (`CP-07`)
  9. Future roadmap (`CP-08`)

## 2. Rules for `.old/` (Strictly Read-Only)

- `.old/` contains the original PSF codebase and serves **only** as a read-only reference.
- **NEVER** modify, delete, move, rename, or overwrite any file inside `.old/`.
- **NEVER** run unknown scripts inside `.old/` without inspecting them first.
- **NEVER** blindly copy entire directories, credentials, logs, caches, temporary files, installed `vendor/` dependencies, or PortalPass-specific business logic.
- Always verify third-party licenses and intellectual property before incorporating external code.
- `.old/` is excluded in `.gitignore` and must never appear in distribution artifacts.

## 3. Identity

- `Mammu` (`mammu/framework`, namespace `Mammu\`) is the official project identity; the public repository is `mammuio/framework`.
- Centralize identity references (package names, namespaces, CLI binary names) and track any future rename points in `.project/DECISIONS.md`.
- The project is distributed under the MIT license approved in `DEC-002`; keep all package and skeleton metadata consistent.

## 4. Coding & Naming Standards

Full examples live in [docs/CODING-STANDARDS.md](docs/CODING-STANDARDS.md). Key rules:

### Language
- All code, classes, interfaces, traits, enums, methods, properties, variables, technical comments, internal framework messages, and public documentation must be in **English**.
- Internal planning documents under `.project/` may be written in Portuguese or English.

### Naming
- `camelCase`: variables, properties, methods, functions, parameters, framework config keys, DTO properties, internal identifiers, new JSON contract fields.
- `PascalCase`: classes, interfaces, traits, enums, namespaces, PHP files representing types.
- `UPPER_SNAKE_CASE`: constants, environment variables, external standards requiring it.
- `kebab-case`: Composer package names, package directories, CLI commands.
- **Never** use `snake_case` for internal variables, methods, or properties.

### External Contracts Compatibility
- Do **not** automatically rename existing database columns, public API fields, environment variables, third-party integration keys, or protocol fields.
- Map external contracts cleanly to internal `camelCase` properties when needed, and record breaking changes in `.project/PORTING.md`.

### PHP Formatting (PSR-12 Variant)
- Opening braces `{` **always on the same line** as the declaration for classes, interfaces, traits, enums, functions, methods, and control structures.
- Closing braces `}` on their own line; `else`, `elseif`, `catch`, `finally` on the same line as the preceding closing brace.
- 4 spaces indentation (no tabs), UTF-8 without BOM, LF line endings, single trailing newline, no closing `?>` in PHP-only files, prefer `<= 120` chars per line, single quotes when not interpolating, trailing commas in multiline arrays/arguments/parameters, **always import classes/interfaces/enums/exceptions with `use` at the top of the file (never use inline FQCNs like `\RuntimeException` or `\Mammu\Http\Response` in code)**, and remove unused imports.
- `declare(strict_types=1);` in all new files; apply to ported files after verifying behavior.
- Native parameter, property, and return types; `readonly` for true immutability; enums where appropriate; avoid untyped `mixed` without justification; PHPDoc only for generics/array shapes or non-obvious contracts.

## 5. Architecture Rules

- Prefer composition over inheritance.
- Use dependency injection; avoid circular dependencies, premature abstractions, mutable singletons, hidden global state, and request-scoped static state.
- Use interfaces/contracts for drivers and public boundaries; do not create interfaces blindly for every class.
- Separate business logic from infrastructure and configuration from runtime execution.
- Keep optional modules decoupled; prefer mature libraries over reinventing wheels.
- Convenience facades/static helpers are allowed only when they delegate cleanly to framework-managed services.
- Do not create empty directories, stub classes, or interfaces for future unimplemented features.

## 6. Persistent Worker & FrankenPHP Compatibility

The framework must run cleanly in both traditional PHP (FPM/CLI) and persistent worker runtimes (FrankenPHP worker mode):

- Audit every ported component for persistent-state hazards: auth state, user data, sessions, globals, singletons, static properties, persistent DB/Redis connections, output buffers, open transactions, accumulated event listeners, memory leaks, and mutated runtime config.
- Classify services explicitly by scope: **Application**, **Worker**, **Request**, or **Job**.
- Provide explicit initialization, reset, and shutdown hooks where needed.
- Write dedicated request-isolation tests verifying zero cross-request state leakage.

## 7. Error Handling & Security

- Use specific exceptions; never swallow exceptions silently; preserve original `$previous` exceptions.
- Never call `die` or `exit` inside framework libraries.
- Never log secrets or credentials; validate external inputs; use prepared statements.
- Enforce authorization at clear boundaries; never expose admin/debug endpoints publicly by default.
- Never enable experimental features automatically or run destructive actions without authorization.
- Check third-party dependency licenses before adoption.

## 8. Development Tooling & Quality Checks

Run these Composer scripts before concluding any code task:

- `composer format` — apply PHP-CS-Fixer formatting
- `composer lint` — verify formatting (`--dry-run --diff`)
- `composer analyse` — run PHPStan static analysis
- `composer test` — run Pest test suite
- `composer check` — run lint + analyse + test

## 9. Task Execution Protocol (15 Steps)

This protocol applies to maintainer tasks tracked in the local `.project/` directory. Public contributors without that
internal directory should follow [CONTRIBUTING.md](CONTRIBUTING.md) and the related GitHub issue instead; internal
planning files are not required to contribute.

Maintainer agents must follow this sequence:

1. Read `AGENTS.md`.
2. Read `.project/STATE.md`.
3. Read `.project/CHECKPOINTS.md`.
4. Read `.project/HANDOFF.md`.
5. Consult `.project/DECISIONS.md` and relevant ADRs in `docs/adr/`.
6. Identify the requested task or next eligible task in `.project/BACKLOG.md` / `.project/tasks/`.
7. Verify all task dependencies are satisfied.
8. Check Git status and active task files to confirm no other agent is modifying the same files.
9. Mark the task as `IN_PROGRESS` in its task file and `.project/STATE.md`.
10. Implement or port according to the porting process (analyse -> target -> namespaces -> naming -> formatting -> typing -> decouple -> preserve behavior -> tests).
11. Run `composer check` (lint, analyse, test).
12. Update relevant documentation (`docs/`, `PORTING.md`, `CHANGELOG.md` if applicable).
13. Record execution results and test evidence in the task file.
14. Mark the task as `DONE` (or `BLOCKED` with reason) and update `.project/STATE.md` and `.project/CHECKPOINTS.md`.
15. Update `.project/HANDOFF.md` before ending or handing off the session.

### Rules for Scope & Parallel Execution
- If asked for a specific task, do not execute unrelated tasks.
- Never advance past a checkpoint without verifying all of its acceptance criteria.
- For parallel agents: assign disjoint modules/files, inspect `git status` before editing, use branches or Git worktrees when appropriate, avoid destructive Git commands, never auto-merge conflicting edits, and coordinate updates to `.project/` control files. Markdown state files are not transactional locks.

## 10. Documentation Rules

- Documentation must reflect actual implemented behavior—never document planned features as already implemented.
- Avoid duplicating rules across documents; link to canonical files instead.
