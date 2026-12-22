<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use App\Doctrine\VectorType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\MariaDB1010Platform;
use PHPUnit\Framework\TestCase;

final class VectorTypeTest extends TestCase
{
    public function testItDeclaresANativeVectorColumn(): void
    {
        self::assertSame('VECTOR(1024)', (new VectorType())->getSQLDeclaration(['length' => 1024], new MariaDB1010Platform()));
    }

    public function testADeclarationWithoutDimensionsIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new VectorType())->getSQLDeclaration([], new MariaDB1010Platform());
    }

    public function testVectorsAreLittleEndianFloat32AndRoundTrip(): void
    {
        $type = new VectorType();
        $platform = new MariaDB1010Platform();

        $binary = $type->convertToDatabaseValue([1.0, -0.5, 0.25], $platform);

        // MariaDB stores VECTOR as little-endian IEEE-754 float32: 1.0 is 00 00 80 3F.
        self::assertSame('0000803f000000bf0000803e', bin2hex((string) $binary));
        self::assertSame([1.0, -0.5, 0.25], $type->convertToPHPValue($binary, $platform));
        self::assertSame(ParameterType::BINARY, $type->getBindingType());
    }

    public function testFloat32PrecisionIsKept(): void
    {
        $value = 0.123456789;
        $back = VectorType::unpack(VectorType::pack([$value]))[0];

        self::assertEqualsWithDelta($value, $back, 1e-7);
    }

    public function testNullStaysNull(): void
    {
        $platform = new MariaDB1010Platform();

        self::assertNull((new VectorType())->convertToDatabaseValue(null, $platform));
        self::assertNull((new VectorType())->convertToPHPValue(null, $platform));
    }

    public function testBadValuesAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new VectorType())->convertToDatabaseValue(['a' => 1.0], new MariaDB1010Platform());
    }

    public function testATruncatedBinaryIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        VectorType::unpack("\x00\x00\x80");
    }
}
