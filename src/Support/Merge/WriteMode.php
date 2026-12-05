<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Support\Merge;

/**
 * Who owns the content being written.
 */
enum WriteMode: string
{
    /**
     * Anvil owns the whole file. It is regenerated, so hand edits are possible
     * and three-way merge applies (unless MergeOptOuts says otherwise).
     */
    case Generated = 'generated';

    /**
     * The caller owns the content: it has already combined what is on disk with
     * what it adds (a provider entry, a route group, a gate definition) and
     * wants the result written exactly as given. Never merged, never stamped,
     * never given a blob — a merge base for an accumulating file would pit the
     * merge against the idempotent-append logic that already guards it.
     */
    case Append = 'append';
}
