<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Services;

use kintai\Core\Services\HttpFetcher;
use PHPUnit\Framework\TestCase;

final class HttpFetcherTest extends TestCase
{
    public function testClientRefusalsKeepTheirBodyWhileRateLimitAndServerErrorsAreTransient(): void
    {
        foreach ([200 => false, 403 => false, 404 => false, 409 => false, 429 => true, 500 => true, 503 => true] as $status => $transient) {
            $this->assertSame($transient, HttpFetcher::isTransientStatus($status), "HTTP $status");
        }
    }
}
