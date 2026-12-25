<?php

declare(strict_types=1);

namespace kintai\Tests\Unit\Core;

use kintai\Core\Container;
use PHPUnit\Framework\TestCase;

/** Un paramètre de type union n'a pas de classe unique à instancier : valeur par défaut, sinon erreur claire. */
final class ContainerUnionTypeTest extends TestCase
{
    public function testUnionParameterFallsBackToItsDefaultValue(): void
    {
        $object = new class (7) {
            public function __construct(public int|string $value = 'defaut') {}
        };

        $this->assertSame('defaut', (new Container())->make($object::class)->value);
    }

    public function testUnionParameterWithoutDefaultIsReportedClearly(): void
    {
        $object = new class (7) {
            public function __construct(public int|string $value) {}
        };

        $this->expectException(\RuntimeException::class);
        (new Container())->make($object::class);
    }
}
