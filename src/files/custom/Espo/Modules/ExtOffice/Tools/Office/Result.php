<?php

namespace Espo\Modules\ExtOffice\Tools\Office;

class Result
{
    public function __construct(
        private string $contents,
        private ?string $filename,
        private string $mimeType,
    ) {}

    public function getContents(): string
    {
        return $this->contents;
    }

    public function getFilename(): ?string
    {
        return $this->filename;
    }

    public function getMimeType(): string
    {
        return $this->mimeType;
    }
}
