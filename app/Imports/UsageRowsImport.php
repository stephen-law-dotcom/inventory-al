<?php

namespace App\Imports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class UsageRowsImport implements ToCollection, WithHeadingRow
{
    public Collection $rows;

    public function __construct()
    {
        $this->rows = collect();
    }

    /**
     * Menyimpan koleksi pertama dan mengabaikan sheet tambahan dalam file.
     */
    public function collection(Collection $rows): void
    {
        if ($this->rows->isEmpty()) {
            $this->rows = $rows;
        }
    }
}
