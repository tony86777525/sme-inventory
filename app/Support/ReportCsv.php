<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportCsv
{
    public static function download(string $filename, array $headers, iterable $rows, Closure $fields): StreamedResponse
    {
        return response()->streamDownload(function () use ($headers, $rows, $fields): void {
            $output = fopen('php://output', 'wb');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, $headers, ',', '"', '');

            try {
                DB::transaction(function () use ($rows, $fields, $output): void {
                    foreach ($rows as $row) {
                        fputcsv($output, $fields($row), ',', '"', '');
                    }
                });
            } finally {
                fclose($output);
            }
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public static function text(?string $value): string
    {
        $value ??= '';

        return preg_match('/\A(?:[\p{Z}\x00-\x20]*[=+@＝＋＠－-]|[\t\r\n])/u', $value) ? "'".$value : $value;
    }
}
