<?php
// src/AI/Mcp/OAuth/Pkce.php
// Copyright (c) 2026 The Solo Software Group

namespace TSSG\Works\AI\Mcp\OAuth;

defined('ABSPATH') || exit;

/**
 * Proof Key for Code Exchange (RFC 7636), S256 only. Every app that
 * connects is a public client, so the verifier is the one thing
 * that proves the token request comes from the same program that
 * started the sign-in; a code intercepted on its way back is
 * worthless without it.
 */
final class Pkce
{
    public static function challengeValid(string $challenge): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_-]{43,128}$/', $challenge);
    }

    public static function verifierValid(string $verifier): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier);
    }

    public static function verify(string $verifier, string $challenge): bool
    {
        if (!self::verifierValid($verifier) || !self::challengeValid($challenge)) {
            return false;
        }

        $computed = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return hash_equals($challenge, $computed);
    }
}
