<?php

namespace App\Services\BulkImport;

abstract class AbstractEntityImporter
{
    abstract public function importKey(): string;

    abstract public function fileName(): string;

    /**
     * @param  list<array<string, string|null>>  $rows
     */
    abstract public function import(array $rows, ImportContext $context): void;

    protected function shouldWrite(ImportContext $context): bool
    {
        return ! $context->dryRun;
    }
}
