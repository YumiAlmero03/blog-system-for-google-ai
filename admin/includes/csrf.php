<?php
declare(strict_types=1);

const CSRF_MAX_SESSION_TOKENS = 20;

function csrf_remember_token(string $token): void
{
    $tokens = isset($_SESSION['csrf_tokens']) && is_array($_SESSION['csrf_tokens'])
        ? array_values(array_filter($_SESSION['csrf_tokens'], 'is_string'))
        : [];
    $tokens = array_values(array_filter(
        $tokens,
        static fn (string $existing): bool => !hash_equals($existing, $token)
    ));
    $tokens[] = $token;
    if (count($tokens) > CSRF_MAX_SESSION_TOKENS) {
        $tokens = array_slice($tokens, -CSRF_MAX_SESSION_TOKENS);
    }
    $_SESSION['csrf_tokens'] = $tokens;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    csrf_remember_token($_SESSION['csrf_token']);

    return $_SESSION['csrf_token'];
}

function csrf_input(): string
{
    return '<input type="hidden" name="csrf_token" value="' . h(csrf_token()) . '">';
}

function csrf_validate(?string $token): bool
{
    if (!is_string($token) || $token === '') {
        return false;
    }

    if (isset($_SESSION['csrf_token']) && is_string($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token)) {
        return true;
    }

    if (isset($_SESSION['csrf_tokens']) && is_array($_SESSION['csrf_tokens'])) {
        foreach ($_SESSION['csrf_tokens'] as $validToken) {
            if (is_string($validToken) && hash_equals($validToken, $token)) {
                return true;
            }
        }
    }

    return false;
}

function csrf_rotate(bool $clearPrevious = false): void
{
    if ($clearPrevious) {
        $_SESSION['csrf_tokens'] = [];
    } elseif (!empty($_SESSION['csrf_token']) && is_string($_SESSION['csrf_token'])) {
        csrf_remember_token($_SESSION['csrf_token']);
    }

    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    csrf_remember_token($_SESSION['csrf_token']);
}
