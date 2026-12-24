<?php

namespace Modules\McpServer\Upgrade;

final class Release
{
    public function __construct(
        public readonly string $tag,
        public readonly string $version,
        public readonly string $zipUrl,
        public readonly string $checksumUrl,
        public readonly string $pageUrl,
        public readonly string $notes,
        public readonly ?string $signatureUrl = null
    ) {
    }

    public function zipName(): string
    {
        return 'McpServer-'.$this->version.'.zip';
    }
}
