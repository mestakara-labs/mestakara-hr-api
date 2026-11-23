<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;

/**
 * Daftar berhalaman web: { items, meta: { current_page, per_page, total, last_page } } (bentuk yang sama dengan
 * /audit-logs). per_page = angka (bawaan 25, maks 200) atau "all" = semua baris dalam satu halaman.
 */
final class Paginated
{
    public const DEFAULT_PER_PAGE = 25;

    public const MAX_PER_PAGE = 200;

    /**
     * @param  callable(mixed): mixed  $map  pembentuk satu baris
     * @param  array<string, mixed>  $extraMeta
     * @return array{items: list<mixed>, meta: array<string, mixed>}
     */
    public static function of(Builder $query, mixed $perPage, mixed $page, callable $map, array $extraMeta = []): array
    {
        if ($perPage === 'all') {
            $items = $query->get()->map($map)->values()->all();
            $total = count($items);

            return ['items' => $items, 'meta' => [
                'current_page' => 1, 'per_page' => max($total, 1), 'total' => $total, 'last_page' => 1, ...$extraMeta,
            ]];
        }

        $size = min(max((int) ($perPage ?: self::DEFAULT_PER_PAGE), 1), self::MAX_PER_PAGE);
        $paginator = $query->paginate($size, ['*'], 'page', max((int) ($page ?: 1), 1));

        return ['items' => $paginator->getCollection()->map($map)->values()->all(), 'meta' => [
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'last_page' => $paginator->lastPage(),
            ...$extraMeta,
        ]];
    }

    /**
     * Paginasi query builder biasa (bukan Eloquent), mis. gabungan UNION. Item = baris mentah (stdClass); pemanggil
     * mengubahnya sendiri.
     *
     * @param  array<string, mixed>  $extraMeta
     * @return array{items: list<mixed>, meta: array<string, mixed>}
     */
    public static function ofQuery(QueryBuilder $query, mixed $perPage, mixed $page, array $extraMeta = []): array
    {
        if ($perPage === 'all') {
            return self::ofCollection($query->get(), 'all', 1, $extraMeta);
        }

        $size = min(max((int) ($perPage ?: self::DEFAULT_PER_PAGE), 1), self::MAX_PER_PAGE);
        $paginator = $query->paginate($size, ['*'], 'page', max((int) ($page ?: 1), 1));

        return ['items' => $paginator->getCollection()->values()->all(), 'meta' => [
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'last_page' => $paginator->lastPage(),
            ...$extraMeta,
        ]];
    }

    /**
     * Paginasi koleksi yang sudah dihitung di memori.
     *
     * @param  Collection<int, mixed>  $rows
     * @param  array<string, mixed>  $extraMeta
     * @return array{items: list<mixed>, meta: array<string, mixed>}
     */
    public static function ofCollection(Collection $rows, mixed $perPage, mixed $page, array $extraMeta = []): array
    {
        $total = $rows->count();
        if ($perPage === 'all') {
            return ['items' => $rows->values()->all(), 'meta' => [
                'current_page' => 1, 'per_page' => max($total, 1), 'total' => $total, 'last_page' => 1, ...$extraMeta,
            ]];
        }

        $size = min(max((int) ($perPage ?: self::DEFAULT_PER_PAGE), 1), self::MAX_PER_PAGE);
        $current = max((int) ($page ?: 1), 1);

        return ['items' => $rows->slice(($current - 1) * $size, $size)->values()->all(), 'meta' => [
            'current_page' => $current,
            'per_page' => $size,
            'total' => $total,
            'last_page' => max((int) ceil($total / $size), 1),
            ...$extraMeta,
        ]];
    }
}
