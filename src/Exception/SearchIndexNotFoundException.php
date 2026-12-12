<?php

declare(strict_types=1);

namespace Semitexa\Search\Exception;

final class SearchIndexNotFoundException extends \RuntimeException
{
    /** @param list<string> $registered the index names that are registered, for the message */
    public function __construct(string $indexName, array $registered = [])
    {
        parent::__construct(sprintf(
            "Search index '%s' is not registered%s",
            $indexName,
            $registered === [] ? ' (no index is registered)' : '; registered: ' . implode(', ', $registered),
        ));
    }
}
