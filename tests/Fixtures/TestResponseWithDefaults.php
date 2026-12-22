<?php

declare(strict_types=1);

namespace Freema\N8nBundle\Tests\Fixtures;

class TestResponseWithDefaults
{
    /**
     * @param list<string> $tags
     */
    public function __construct(
        public readonly string $status,
        public readonly int $score = 50,
        public readonly array $tags = ['none'],
        public readonly ?string $note = 'no note',
    ) {
    }
}
