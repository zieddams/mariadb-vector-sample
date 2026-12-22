<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;

/**
 * MariaDB's native VECTOR(n) column (MariaDB 11.7+), as a list of floats in PHP.
 *
 * MariaDB stores a vector as n little-endian 32-bit floats and accepts and returns that binary
 * string, so no VEC_FromText() round trip is needed.
 */
final class VectorType extends Type
{
    public const NAME = 'vector';

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        $dimensions = $column['length'] ?? null;
        if (!\is_int($dimensions) || $dimensions < 1) {
            throw new \InvalidArgumentException('A vector column needs its number of dimensions as "length".');
        }

        return \sprintf('VECTOR(%d)', $dimensions);
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }
        if (!\is_array($value) || !array_is_list($value) || [] === $value) {
            throw new \InvalidArgumentException('A vector must be a non-empty list of floats.');
        }

        return self::pack($value);
    }

    /**
     * @return list<float>|null
     */
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?array
    {
        if (null === $value) {
            return null;
        }
        if (\is_resource($value)) {
            $value = stream_get_contents($value);
        }
        if (!\is_string($value)) {
            throw new \InvalidArgumentException('A vector from the database must be a binary string.');
        }

        return self::unpack($value);
    }

    public function getBindingType(): ParameterType
    {
        return ParameterType::BINARY;
    }

    /**
     * @param array<mixed> $vector
     */
    public static function pack(array $vector): string
    {
        foreach ($vector as $value) {
            if (!\is_float($value) && !\is_int($value)) {
                throw new \InvalidArgumentException('A vector may only hold numbers.');
            }
        }

        return pack('g*', ...$vector);
    }

    /**
     * @return list<float>
     */
    public static function unpack(string $binary): array
    {
        if ('' === $binary || 0 !== \strlen($binary) % 4) {
            throw new \InvalidArgumentException('A packed vector must be a non-empty multiple of 4 bytes.');
        }

        $values = unpack('g*', $binary);
        if (false === $values) {
            throw new \InvalidArgumentException('Cannot unpack the vector.');
        }

        $vector = [];
        foreach ($values as $value) {
            $vector[] = (float) $value;
        }

        return $vector;
    }
}
