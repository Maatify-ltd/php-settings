<?php

declare(strict_types=1);

namespace Maatify\Settings\DTO;

/**
 * Immutable ordered collection of {@see SettingListItemDTO}, iterable and JSON-serializable.
 *
 * Iteration and serialization preserve the order of the items given at construction; the
 * collection performs no sorting, filtering or deduplication.
 *
 * @implements \IteratorAggregate<int, SettingListItemDTO>
 */
final readonly class SettingCollectionDTO implements \IteratorAggregate, \JsonSerializable
{
    /** @var list<SettingListItemDTO> */
    private array $items;

    /** @param list<SettingListItemDTO> $items the items, kept in the given order */
    public function __construct(array $items)
    {
        $this->items = $items;
    }

    /** @return \ArrayIterator<int, SettingListItemDTO> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->items);
    }

    /**
     * Returns the items in order; each item serializes through {@see SettingListItemDTO::jsonSerialize()}.
     */
    public function jsonSerialize(): mixed
    {
        return $this->items;
    }
}
