<?php

namespace Tests\Unit;

use App\Exceptions\InvalidSessionToken;
use App\Services\Shopify\SessionToken;
use PHPUnit\Framework\TestCase;

class SessionTokenTest extends TestCase
{
    private const KEY = 'test-api-key';

    private const SECRET = 'test-api-secret';

    public function test_decodes_a_valid_token(): void
    {
        $claims = $this->verifier()->decode($this->token());

        $this->assertSame('demo.myshopify.com', SessionToken::shopFromClaims($claims));
        $this->assertSame('42', $claims['sub']);
    }

    public function test_rejects_a_bad_signature(): void
    {
        $this->expectException(InvalidSessionToken::class);

        $this->verifier()->decode($this->token(secret: 'wrong-secret'));
    }

    public function test_rejects_an_expired_token(): void
    {
        $this->expectException(InvalidSessionToken::class);

        $this->verifier()->decode($this->token(['exp' => time() - 120]));
    }

    public function test_rejects_a_token_for_another_app(): void
    {
        $this->expectException(InvalidSessionToken::class);

        $this->verifier()->decode($this->token(['aud' => 'other-app']));
    }

    public function test_rejects_mismatched_issuer_and_destination(): void
    {
        $this->expectException(InvalidSessionToken::class);

        $this->verifier()->decode($this->token(['iss' => 'https://evil.myshopify.com/admin']));
    }

    public function test_rejects_non_shopify_destination(): void
    {
        $this->expectException(InvalidSessionToken::class);

        $this->verifier()->decode($this->token(['iss' => 'https://evil.com/admin', 'dest' => 'https://evil.com']));
    }

    /** @return array<string, array{0: array}> */
    public static function notAdminTokens(): array
    {
        return [
            'extension token (bare dest, no iss)' => [['iss' => null, 'dest' => 'demo.myshopify.com']],
            'issuer without /admin' => [['iss' => 'https://demo.myshopify.com']],
            'issuer with another path' => [['iss' => 'https://demo.myshopify.com/checkout']],
            'issuer with a longer path' => [['iss' => 'https://demo.myshopify.com/admin/x']],
            'destination with a path' => [['dest' => 'https://demo.myshopify.com/admin']],
            'plain http' => [['iss' => 'http://demo.myshopify.com/admin', 'dest' => 'http://demo.myshopify.com']],
        ];
    }

    /** @dataProvider notAdminTokens */
    #[\PHPUnit\Framework\Attributes\DataProvider('notAdminTokens')]
    public function test_admin_routes_need_the_exact_admin_issuer_and_destination(array $claims): void
    {
        $this->expectException(InvalidSessionToken::class);

        $this->verifier()->decode($this->token($claims));
    }

    public function test_extension_tokens_are_accepted_only_where_asked_for(): void
    {
        $claims = $this->verifier()->decode($this->token(['iss' => null, 'dest' => 'demo.myshopify.com', 'sub' => 'gid://shopify/Customer/1']), extension: true);
        $this->assertSame('demo.myshopify.com', $claims['dest']);
    }

    private function verifier(): SessionToken
    {
        return new SessionToken(self::KEY, self::SECRET);
    }

    private function token(array $overrides = [], string $secret = self::SECRET): string
    {
        $claims = array_merge([
            'iss' => 'https://demo.myshopify.com/admin',
            'dest' => 'https://demo.myshopify.com',
            'aud' => self::KEY,
            'sub' => '42',
            'exp' => time() + 60,
            'nbf' => time() - 1,
            'iat' => time() - 1,
            'jti' => 'abc',
            'sid' => 'def',
        ], $overrides);

        $encode = fn (array $data) => rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=');
        $signingInput = $encode(['alg' => 'HS256', 'typ' => 'JWT']).'.'.$encode($claims);
        $signature = rtrim(strtr(base64_encode(hash_hmac('sha256', $signingInput, $secret, true)), '+/', '-_'), '=');

        return "{$signingInput}.{$signature}";
    }
}
