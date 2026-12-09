# Coding Standards

Mammu follows a PSR-12 derivative with **same-line opening braces**, strict typing where safe, and consistent English `camelCase` / `PascalCase` naming.

## 1. Language

- All code, identifiers, comments, internal framework messages, and public documentation must be in **English**.

## 2. Naming Conventions

| Element | Convention | Example |
| :--- | :--- | :--- |
| Classes, Interfaces, Traits, Enums, Namespaces | `PascalCase` | `CacheManager`, `Mammu\Http\Router` |
| Variables, Properties, Methods, Functions, Parameters | `camelCase` | `$userId`, `getUserById()` |
| Config keys (framework), DTO properties, new JSON keys | `camelCase` | `'cacheDriver'`, `$maxRetries` |
| Constants, Environment variables | `UPPER_SNAKE_CASE` | `DEFAULT_TTL`, `APP_ENV` |
| Composer packages, Package directories, CLI commands | `kebab-case` | `mammu/framework`, `queue-worker` |

### Incorrect vs Correct

```php
// Incorrect: snake_case internal identifiers and next-line braces
class user_repository
{
    public function get_user_by_id(int $user_id)
    {
        $cache_key = 'user_' . $user_id;
        return $cache_key;
    }
}
```

```php
<?php

declare(strict_types=1);

namespace Mammu\Users;

// Correct: PascalCase type, camelCase identifiers, same-line braces, strict types
final class UserRepository {
    public function getUserById(int $userId): ?User {
        $cacheKey = 'user_' . $userId;

        return $this->findByCacheKey($cacheKey);
    }
}
```

## 3. External Contract Compatibility

Do **not** rename existing database columns, external API payload keys, environment variables, or third-party protocol fields just to force `camelCase`. Map external keys to internal `camelCase` properties at the boundary:

```php
// External DB row / API payload uses snake_case; internal DTO uses camelCase
public static function fromArray(array $row): self {
    return new self(
        userId: (int) $row['user_id'],
        createdAt: (string) $row['created_at'],
    );
}
```

## 4. Formatting Rules

- Opening brace `{` **always on the same line** for classes, interfaces, traits, enums, functions, methods, and control structures.
- Closing brace `}` on its own line.
- `else`, `elseif`, `catch`, and `finally` on the same line as the preceding `}`.
- 4 spaces indentation (no tabs), LF line endings, UTF-8 without BOM, single trailing newline, no closing `?>` in PHP-only files.
- Single quotes when no interpolation is needed; trailing commas in multiline arrays, arguments, and parameters; ordered, unused-free imports.
- **Always import classes, interfaces, traits, enums, and exceptions with `use` at the top of the file.** Never reference classes with inline namespaces or leading backslashes (e.g., use `use Throwable;` / `use RuntimeException;` at the top, never `\Throwable` or `\RuntimeException` inline).

```php
if ($condition) {
    $this->execute();
} else {
    $this->fallback();
}

try {
    $this->process();
} catch (\Throwable $exception) {
    $this->handle($exception);
} finally {
    $this->cleanup();
}
```

## 5. Typing & Architecture

- Add `declare(strict_types=1);` to all new files, and to ported files after validating call sites.
- Use native types on properties, parameters, and return values.
- Use `readonly` when values are immutable; use `enum` for closed value sets.
- Prefer composition and dependency injection over static singletons or hidden global state.
- Keep request-scoped state strictly isolated for FrankenPHP / persistent worker compatibility.
