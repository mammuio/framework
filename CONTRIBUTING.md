# Contributing to Mammu

Thank you for contributing to Mammu.

## Prerequisites

- Read [AGENTS.md](AGENTS.md) and [docs/CODING-STANDARDS.md](docs/CODING-STANDARDS.md).
- Ensure PHP 8.2+ and Composer are available locally.
- The `.project/` directory and the legacy `.old/` checkout are maintainer-only local resources; they are not required
  for public contributions.

## Workflow

1. Check [docs/ROADMAP.md](docs/ROADMAP.md) and the related GitHub issue to confirm the proposed scope.
2. Create a focused branch from `main` and keep unrelated changes out of the contribution.
3. Never modify files inside `.old/` when working in a maintainer checkout; it is a read-only legacy reference.
4. Write all code, comments, and public docs in English using `camelCase` for variables/methods/properties and
   `PascalCase` for types/namespaces.
5. Keep opening braces `{` on the same line as declarations and control structures.
6. Run `composer check` (`lint`, `analyse`, `test`) before submitting changes.
7. Update relevant public documentation and `CHANGELOG.md` when behavior changes.
8. Open a pull request describing the change, validation performed, and any compatibility impact.

Maintainers with the local `.project/` directory must also follow the internal task protocol in
[AGENTS.md](AGENTS.md#9-task-execution-protocol-15-steps), including state and handoff updates.
