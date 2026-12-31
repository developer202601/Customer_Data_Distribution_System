<?php

namespace App\Support;

use App\Jobs\BuildExportXlsx;
use App\Models\CallCenterReport;
use App\Models\DatasetExport;
use App\Models\MasterDatasetProcess;
use App\Models\MasterDatasetRow;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Cell as SpoutCell;
use OpenSpout\Common\Entity\Cell\StringCell as SpoutStringCell;
use OpenSpout\Common\Entity\Row as SpoutRow;
use OpenSpout\Reader\CSV\Reader as SpoutCsvReader;
use OpenSpout\Writer\CSV\Writer as SpoutCsvWriter;
use OpenSpout\Writer\WriterInterface as SpoutWriterInterface;
use OpenSpout\Writer\XLSX\Writer as SpoutXlsxWriter;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MasterDatasetExportService
{
    /**
     * Store export to disk using Spout for large datasets (XLSX or CSV).
     *
     * @param  string  $format  'xlsx' or 'csv'
     */
    public function storeToDiskWithSpout(
        MasterDatasetProcess $process,
        string $label,
        Builder $query,
        Filesystem $disk,
        string $path,
        string $format = 'xlsx'
    ): void {
        $columns = $this->exportColumnsWithArrearsLabel($query);
        $headerRow = array_values($columns);
        $activeColumns = array_keys($columns);
        $selectColumns = array_filter($activeColumns, fn ($column) => $column !== 'dataset_month');
        if (! in_array('id', $selectColumns, true)) {
            $selectColumns[] = 'id';
        }
        $chunkSize = 2000;

        $tempFile = tempnam(sys_get_temp_dir(), 'export_');
        if ($tempFile === false) {
            throw new RuntimeException('Unable to allocate temporary storage while generating the export workbook.');
        }

        /** @var SpoutWriterInterface $writer */
        if ($format === 'csv') {
            $writer = new SpoutCsvWriter;
        } else {
            $writer = new SpoutXlsxWriter;
        }
        $writer->openToFile($tempFile);
        $writer->addRow(SpoutRow::fromValues($headerRow));

        $dataQuery = (clone $query);
        if (! empty($selectColumns)) {
            $dataQuery = $dataQuery->select($selectColumns);
        }

        $dataQuery->chunkById($chunkSize, function ($rows) use ($writer, $process, $activeColumns) {
            foreach ($rows as $row) {
                $rowData = [];
                foreach ($activeColumns as $attribute) {
                    $rowData[] = $this->formatValue($process, $row, $attribute);
                }
                $writer->addRow(SpoutRow::fromValues($rowData));
            }
        });

        $writer->close();

        $directory = trim(dirname($path), '/');
        if ($directory !== '' && $directory !== '.') {
            $disk->makeDirectory($directory);
        }

        $stream = fopen($tempFile, 'rb');
        if ($stream === false) {
            @unlink($tempFile);
            throw new RuntimeException('Unable to read the temporary export workbook.');
        }

        try {
            if (! $disk->put($path, $stream)) {
                throw new RuntimeException('Failed to persist the export workbook to storage.');
            }
        } finally {
            fclose($stream);
            @unlink($tempFile);
        }
    }

    /**
     * Stream export using Spout for large datasets (XLSX or CSV).
     *
     * @param  string  $format  'xlsx' or 'csv'
     */
    public function streamWithSpout(MasterDatasetProcess $process, string $filename, Builder $query, string $format = 'xlsx'): StreamedResponse
    {
        $columns = $this->exportColumnsWithArrearsLabel($query);
        $headerRow = array_values($columns);
        $activeColumns = array_keys($columns);
        $selectColumns = array_filter($activeColumns, fn ($column) => $column !== 'dataset_month');
        if (! in_array('id', $selectColumns, true)) {
            $selectColumns[] = 'id';
        }

        $chunkSize = 2000;

        return response()->streamDownload(function () use ($process, $query, $selectColumns, $headerRow, $activeColumns, $chunkSize, $format) {
            /** @var SpoutWriterInterface $writer */
            if ($format === 'csv') {
                $writer = new SpoutCsvWriter;
            } else {
                $writer = new SpoutXlsxWriter;
            }
            $writer->openToFile('php://output');
            $writer->addRow(SpoutRow::fromValues($headerRow));

            $dataQuery = (clone $query);
            if (! empty($selectColumns)) {
                $dataQuery = $dataQuery->select($selectColumns);
            }

            $dataQuery->chunkById($chunkSize, function ($rows) use ($writer, $process, $activeColumns) {
                foreach ($rows as $row) {
                    $rowData = [];
                    foreach ($activeColumns as $attribute) {
                        $rowData[] = $this->formatValue($process, $row, $attribute);
                    }
                    $writer->addRow(SpoutRow::fromValues($rowData));
                }
            });

            $writer->close();
        }, $filename, [
            'Content-Type' => $format === 'csv'
                ? 'text/csv'
                : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Stream a workbook with one row per account (including its latest caller
     * response) and a second sheet listing every response in the report.
     */
    public function streamWithResponses(
        MasterDatasetProcess $process,
        CallCenterReport $report,
        string $filename,
        Builder $query
    ): StreamedResponse {
        $columns = $this->exportColumnsWithArrearsLabel($query);
        $activeColumns = array_keys($columns);
        $selectColumns = array_values(array_filter($activeColumns, fn ($column) => $column !== 'dataset_month'));
        // exclusion_reason is only exported for rows flagged as excluded.
        array_push($selectColumns, 'id', 'excluded');

        return response()->streamDownload(function () use ($process, $report, $query, $columns, $activeColumns, $selectColumns) {
            // Large segments can take longer than the default web request limit.
            set_time_limit(0);

            $chunkSize = 2000;
            $writer = new SpoutXlsxWriter;
            $writer->openToFile('php://output');

            $writer->getCurrentSheet()->setName('Accounts');
            $writer->addRow($this->textSafeRow([...array_values($columns), ...self::LATEST_RESPONSE_HEADERS]));

            (clone $query)->select($selectColumns)->chunkById($chunkSize, function ($rows) use ($writer, $process, $report, $activeColumns) {
                $responses = $this->responsesForRows($report, $rows->modelKeys());

                foreach ($rows as $row) {
                    $values = [];
                    foreach ($activeColumns as $attribute) {
                        $values[] = $this->formatValue($process, $row, $attribute);
                    }

                    $rowResponses = $responses->get($row->id);
                    $latest = $rowResponses?->last();

                    array_push(
                        $values,
                        $rowResponses?->count() ?? 0,
                        $latest?->outcome,
                        $latest?->outcome_detail,
                        $latest?->note,
                        $latest ? $this->responseAgent($latest) : null,
                        $latest?->created_at,
                        ...($latest ? $this->responsePaymentValues($latest) : [null, null, null, null])
                    );

                    $writer->addRow($this->textSafeRow($values));
                }
            });

            $writer->addNewSheetAndMakeItCurrent()->setName('Responses');
            $writer->addRow($this->textSafeRow(self::RESPONSE_HEADERS));

            $identityColumns = ['id', 'account_num', 'customer_ref', 'address_name', 'region', 'rtom'];
            (clone $query)->select($identityColumns)->chunkById($chunkSize, function ($rows) use ($writer, $report) {
                $responses = $this->responsesForRows($report, $rows->modelKeys());

                foreach ($rows as $row) {
                    foreach ($responses->get($row->id, []) as $response) {
                        $writer->addRow($this->textSafeRow([
                            $row->account_num,
                            $row->customer_ref,
                            $row->address_name,
                            $row->region,
                            $row->rtom,
                            $response->created_at,
                            $this->responseAgent($response),
                            $response->outcome,
                            $response->outcome_detail,
                            $response->note,
                            ...$this->responsePaymentValues($response),
                        ]));
                    }
                }
            });

            $writer->close();
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Caller responses for the given dataset rows, oldest first, keyed by row id.
     * Joined through every assignment so responses survive a reassignment.
     *
     * @param  array<int>  $rowIds
     */
    private function responsesForRows(CallCenterReport $report, array $rowIds): Collection
    {
        return DB::table('call_center_interactions as i')
            ->join('call_center_row_assignments as a', 'a.id', '=', 'i.assignment_id')
            ->leftJoin('users as u', 'u.id', '=', 'i.agent_id')
            ->where('a.call_center_report_id', $report->id)
            ->where('a.report_type', $report->report_type)
            ->whereIntegerInRaw('a.master_dataset_row_id', $rowIds)
            ->orderBy('i.created_at')
            ->orderBy('i.id')
            ->get([
                'a.master_dataset_row_id',
                'i.agent_id',
                'i.outcome',
                'i.outcome_detail',
                'i.note',
                'i.payment_expected_at',
                'i.paid',
                'i.payment_date',
                'i.paid_amount',
                'i.created_at',
                'u.name as agent_name',
                'u.username as agent_username',
            ])
            ->groupBy('master_dataset_row_id');
    }

    private function responseAgent(object $response): ?string
    {
        $label = $response->agent_name ?: $response->agent_username;

        return $label ?: ($response->agent_id ? 'Agent #'.$response->agent_id : null);
    }

    private function responsePaymentValues(object $response): array
    {
        return [
            $this->formatDate($response->payment_expected_at),
            $response->paid ? 'Yes' : 'No',
            $this->formatDate($response->payment_date),
            $response->paid_amount !== null ? number_format((float) $response->paid_amount, 2, '.', '') : null,
        ];
    }

    /**
     * Build a row whose strings are always text: Row::fromValues() would turn
     * caller-entered text starting with "=" into a live formula.
     */
    private function textSafeRow(array $values): SpoutRow
    {
        return new SpoutRow(array_map(
            fn ($value) => is_string($value) && $value !== ''
                ? new SpoutStringCell(mb_substr($value, 0, self::XLSX_MAX_CELL_LENGTH), null)
                : SpoutCell::fromValue($value),
            $values
        ));
    }

    public function streamCsvAsXlsx(
        Filesystem $disk,
        string $csvPath,
        string $downloadName
    ): StreamedResponse {
        [$localPath, $cleanup] = $this->resolveLocalCsvPath($disk, $csvPath);

        return response()->streamDownload(function () use ($localPath, $cleanup) {
            set_time_limit(0);

            try {
                $this->convertCsvToXlsx($localPath, 'php://output');
            } finally {
                if ($cleanup && is_file($localPath)) {
                    @unlink($localPath);
                }
            }
        }, $downloadName, [
            'Content-Type' => self::XLSX_MIME,
        ]);
    }

    /**
     * Download a stored CSV export as XLSX. OpenSpout sends nothing until the
     * whole workbook is written, so large files are built by a queued job.
     *
     * @return StreamedResponse|null null while the workbook is being prepared
     */
    public function xlsxDownload(DatasetExport $export, string $downloadName): ?StreamedResponse
    {
        $disk = $this->exportDisk($export);
        $prepared = $this->preparedXlsxPath($export);

        if ($disk->exists($prepared)) {
            return $disk->download($prepared, $downloadName, ['Content-Type' => self::XLSX_MIME]);
        }

        if ($disk->size($export->file_path) <= self::XLSX_INLINE_MAX_BYTES) {
            return $this->streamCsvAsXlsx($disk, $export->file_path, $downloadName);
        }

        BuildExportXlsx::dispatch($export->id, $this->xlsxVersion($export));

        return null;
    }

    public function xlsxPendingMessage(DatasetExport $export): string
    {
        return isset($export->meta['xlsx_error'])
            ? 'The last attempt to prepare the XLSX file failed and it is being tried again. Check back in a few minutes, or download the CSV now.'
            : 'The XLSX file is being prepared. Try again in a few minutes, or download the CSV now.';
    }

    /** Queue the XLSX build for an export that is too large to convert on request. */
    public function prepareXlsxIfLarge(DatasetExport $export): void
    {
        $disk = $this->exportDisk($export);

        if ($disk->exists($export->file_path)
            && $disk->size($export->file_path) > self::XLSX_INLINE_MAX_BYTES
            && ! $disk->exists($this->preparedXlsxPath($export))) {
            BuildExportXlsx::dispatch($export->id, $this->xlsxVersion($export));
        }
    }

    /** Identifies the CSV contents, so a regenerated CSV never serves an old workbook. */
    public function xlsxVersion(DatasetExport $export): string
    {
        return substr((string) ($export->file_hash ?: $export->generated_at?->getTimestamp()), 0, 12);
    }

    public function storeXlsx(DatasetExport $export): void
    {
        $disk = $this->exportDisk($export);
        $path = $this->preparedXlsxPath($export);
        [$localPath, $cleanup] = $this->resolveLocalCsvPath($disk, $export->file_path);
        $tempFile = null;

        try {
            $tempFile = tempnam(sys_get_temp_dir(), 'export_xlsx_');
            if ($tempFile === false) {
                throw new RuntimeException('Unable to allocate temporary storage for the XLSX export.');
            }

            $this->convertCsvToXlsx($localPath, $tempFile);

            // The dataset may have been deleted or re-exported in the meantime.
            $current = $export->fresh();
            if (! $current || $current->status !== 'ready' || $this->preparedXlsxPath($current) !== $path) {
                return;
            }

            $stream = fopen($tempFile, 'rb');
            if ($stream === false) {
                throw new RuntimeException('Unable to read the temporary XLSX export.');
            }

            // Moved into place so a download never sees a partly written file.
            try {
                if (! $disk->put($path.'.part', $stream) || ! $disk->move($path.'.part', $path)) {
                    throw new RuntimeException('Failed to persist the XLSX export to storage.');
                }
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            $this->deleteOlderXlsx($disk, $export, $path);
        } finally {
            if ($tempFile) {
                @unlink($tempFile);
            }
            if ($cleanup) {
                @unlink($localPath);
            }
        }
    }

    private function deleteOlderXlsx(Filesystem $disk, DatasetExport $export, string $keep): void
    {
        $base = preg_quote(pathinfo($export->file_path, PATHINFO_FILENAME), '/');

        foreach ($disk->files(dirname($export->file_path)) as $file) {
            if ($file !== $keep && preg_match('/^'.$base.'-[0-9a-f]{10,12}\.xlsx(\.part)?$/', basename($file))) {
                $disk->delete($file);
            }
        }
    }

    private function preparedXlsxPath(DatasetExport $export): string
    {
        return preg_replace('/\.csv$/i', '', $export->file_path).'-'.$this->xlsxVersion($export).'.xlsx';
    }

    private function exportDisk(DatasetExport $export): FilesystemAdapter
    {
        return Storage::disk($export->file_disk ?: config('filesystems.default', 'local'));
    }

    private function convertCsvToXlsx(string $csvPath, string $target): void
    {
        $reader = new SpoutCsvReader;
        $writer = new SpoutXlsxWriter;

        $reader->open($csvPath);
        $writer->openToFile($target);

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $writer->addRow($this->textSafeRow($row->toArray()));
                }
            }
        } finally {
            $writer->close();
            $reader->close();
        }
    }

    private function resolveLocalCsvPath(Filesystem $disk, string $csvPath): array
    {
        if (method_exists($disk, 'path')) {
            $candidate = $disk->path($csvPath);
            if (is_string($candidate) && is_file($candidate)) {
                return [$candidate, false];
            }
        }

        $stream = $disk->readStream($csvPath);
        if ($stream === false) {
            throw new RuntimeException('Unable to read the CSV export from storage.');
        }

        $tempFile = tempnam(sys_get_temp_dir(), 'export_csv_');
        if ($tempFile === false) {
            fclose($stream);
            throw new RuntimeException('Unable to allocate a temporary CSV export file.');
        }

        $tempHandle = fopen($tempFile, 'wb');
        if ($tempHandle === false) {
            fclose($stream);
            @unlink($tempFile);
            throw new RuntimeException('Unable to prepare a temporary CSV export file.');
        }

        stream_copy_to_stream($stream, $tempHandle);
        fclose($stream);
        fclose($tempHandle);

        return [$tempFile, true];
    }

    private const XLSX_MAX_CELL_LENGTH = 32767;

    /** About 4 seconds of conversion (2,700 rows); anything larger is queued. */
    private const XLSX_INLINE_MAX_BYTES = 2 * 1024 * 1024;

    private const XLSX_MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    private const LATEST_RESPONSE_HEADERS = [
        'RESPONSE_COUNT',
        'LATEST_OUTCOME',
        'LATEST_OUTCOME_DETAIL',
        'LATEST_NOTE',
        'LATEST_RESPONSE_BY',
        'LATEST_RESPONSE_AT',
        'PAYMENT_EXPECTED_AT',
        'PAID',
        'PAYMENT_DATE',
        'PAID_AMOUNT',
    ];

    private const RESPONSE_HEADERS = [
        'ACCOUNT_NUM',
        'CUSTOMER_REF',
        'ADDRESS_NAME',
        'REGION',
        'RTOM',
        'RESPONSE_AT',
        'RESPONSE_BY',
        'OUTCOME',
        'OUTCOME_DETAIL',
        'NOTE',
        'PAYMENT_EXPECTED_AT',
        'PAID',
        'PAYMENT_DATE',
        'PAID_AMOUNT',
    ];

    private const EXPORT_COLUMNS = [
        'run_date_raw' => 'RUN_DATE',
        'dataset_month' => 'DATASET_MONTH',
        'region' => 'REGION',
        'rtom' => 'RTOM',
        'customer_ref' => 'CUSTOMER_REF',
        'account_num' => 'ACCOUNT_NUM',
        'installment' => 'INSTALLMENT',
        'account_status' => 'ACCOUNT_STATUS',
        'acct_effect_dtm' => 'ACCT_EFFECT_DTM',
        'bill_seq' => 'BILL_SEQ',
        'bill_month' => 'BILL_MONTH',
        'latest_bill_dtm' => 'LATEST_BILL_DTM',
        'latest_bill_mny' => 'LATEST_BILL_MNY',
        'next_bill_dtm' => 'Next Bill Date',
        'payment_due_dat' => 'PAYMENT_DUE_DAT',
        'invoicing_co_id' => 'INVOICING_CO_ID',
        'invoicing_co_name' => 'INVOICING_CO_NAME',
        'payments_value' => 'PAYMENTS_VALUE',
        'new_arrears_value' => 'ARREARS_VALUE',
        'new_arrears_secondary_value' => 'ARREARS_VALUE_2',
        'credit_score' => 'CREDIT_SCORE',
        'product_seq' => 'PRODUCT_SEQ',
        'product_label' => 'PRODUCT_LABEL',
        'product_id' => 'PRODUCT_ID',
        'product_name' => 'PRODUCT_NAME',
        'start_dat' => 'START_DAT',
        'end_dat' => 'END_DAT',
        'latest_product_status' => 'LATEST_PRODUCT_STATUS',
        'latest_effective_dtm' => 'LATEST_EFFECTIVE_DTM',
        'address_name' => 'ADDRESS_NAME',
        'full_address' => 'FULL_ADDRESS',
        'mobile_contact_tel' => 'MOBILE_CONTACT_TEL',
        'email_address' => 'EMAIL_ADDRESS',
        'billing_centre' => 'BILLING_CENTRE',
        'province' => 'PROVINCE',
        'credit_class_id' => 'CREDIT_CLASS_ID',
        'credit_class_name' => 'CREDIT_CLASS_NAME',
        'bill_handling_code' => 'BILL_HANDLING_CODE',
        'bill_handling_code_name' => 'BILL_HANDLING_CODE_NAME',
        'phone_number' => 'PHONE_NUMBER',
        'account_manager' => 'ACCOUNT_MANAGER',
        'slt_gl_sub_segment' => 'SLT_GL_SUB_SEGMENT',
        'slt_business_line_value' => 'SLT_BUSINESS_LINE_VALUE',
        'age_months' => 'AGE_MONTHS',
        'sales_channel' => 'SALES_CHANNEL',
        'sales_person' => 'SALES_PERSON',
        'medium' => 'MEDIUM',
        'customer_segment' => 'CUSTOMER_SEGMENT',
        'call_reminder' => 'CALL_REMINDER',
        'exclusion_reason' => 'Exclusion Reason',
    ];

    public function stream(
        MasterDatasetProcess $process,
        string $bucket,
        string $label,
        string $filename,
        Builder $query
    ): StreamedResponse {
        $spreadsheet = $this->buildSpreadsheet($process, $label, $query);

        return response()->streamDownload(function () use ($spreadsheet) {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function storeToDisk(
        MasterDatasetProcess $process,
        string $label,
        Builder $query,
        Filesystem $disk,
        string $path
    ): void {
        $spreadsheet = $this->buildSpreadsheet($process, $label, $query);

        $tempFile = tempnam(sys_get_temp_dir(), 'export_');

        if ($tempFile === false) {
            $spreadsheet->disconnectWorksheets();
            throw new RuntimeException('Unable to allocate temporary storage while generating the export workbook.');
        }

        try {
            $writer = new Xlsx($spreadsheet);
            $writer->save($tempFile);
        } finally {
            $spreadsheet->disconnectWorksheets();
        }

        $directory = trim(dirname($path), '/');
        if ($directory !== '' && $directory !== '.') {
            $disk->makeDirectory($directory);
        }

        $stream = fopen($tempFile, 'rb');

        if ($stream === false) {
            @unlink($tempFile);
            throw new RuntimeException('Unable to read the temporary export workbook.');
        }

        try {
            if (! $disk->put($path, $stream)) {
                throw new RuntimeException('Failed to persist the export workbook to storage.');
            }
        } finally {
            fclose($stream);
            @unlink($tempFile);
        }
    }

    private function buildSpreadsheet(MasterDatasetProcess $process, string $label, Builder $query): Spreadsheet
    {
        $columns = $this->exportColumnsWithArrearsLabel($query);
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle($this->truncateSheetTitle($label));

        $sheet->fromArray(array_values($columns), null, 'A1');
        $sheet->freezePane('A2');

        $rowPointer = 2;

        $chunkSize = 2000;
        $activeColumns = array_keys($columns);
        $selectColumns = array_filter($activeColumns, fn ($column) => $column !== 'dataset_month');

        // chunkById requires the id column to be present, so ensure it is always selected.
        if (! in_array('id', $selectColumns, true)) {
            $selectColumns[] = 'id';
        }

        $dataQuery = (clone $query);
        if (! empty($selectColumns)) {
            $dataQuery = $dataQuery->select($selectColumns);
        }

        $dataQuery->chunkById($chunkSize, function ($rows) use (&$rowPointer, $sheet, $process, $columns) {
            $batchData = [];

            /** @var MasterDatasetRow $row */
            foreach ($rows as $row) {
                $batchData[] = $this->mapRow($process, $row, $columns);
            }

            if (! empty($batchData)) {
                $sheet->fromArray($batchData, null, 'A'.$rowPointer);
                $rowPointer += count($batchData);
            }
        });

        if ($rowPointer === 2) {
            $sheet->fromArray([], null, 'A2');
        }

        $dimension = $sheet->calculateWorksheetDimension();
        $sheet->setAutoFilter($dimension);

        return $spreadsheet;
    }

    private function mapRow(MasterDatasetProcess $process, MasterDatasetRow $row, array $columns): array
    {
        $values = [];

        foreach ($columns as $attribute => $label) {
            $values[] = $this->formatValue($process, $row, $attribute);
        }

        return $values;
    }

    private function exportColumnsWithArrearsLabel(Builder $query): array
    {
        $columns = self::EXPORT_COLUMNS;
        $arrearsLabel = $this->resolveArrearsLabel($query);
        $paymentsLabel = $this->resolveColumnLabel($query, 'payments_column', 'PAYMENTS_VALUE');
        $arrearsSecondaryLabel = $this->resolveColumnLabel($query, 'new_arrears_secondary_column', 'ARREARS_VALUE_2');

        $columns['payments_value'] = $paymentsLabel;
        $columns['new_arrears_value'] = $arrearsLabel;
        $columns['new_arrears_secondary_value'] = $arrearsSecondaryLabel;

        return $columns;
    }

    private function resolveArrearsLabel(Builder $query): string
    {
        $label = (clone $query)->limit(1)->value('new_arrears_column');

        return $label && is_string($label) ? $label : 'ARREARS_VALUE';
    }

    private function resolveColumnLabel(Builder $query, string $columnName, string $fallback): string
    {
        $label = (clone $query)->limit(1)->value($columnName);

        return $label && is_string($label) ? $label : $fallback;
    }

    private function formatValue(MasterDatasetProcess $process, MasterDatasetRow $row, string $attribute): mixed
    {
        if ($attribute === 'dataset_month') {
            return $process->dataset_month;
        }

        $value = $row->{$attribute};

        return match ($attribute) {
            'run_date_raw' => $value,
            'acct_effect_dtm', 'next_bill_dtm', 'payment_due_dat', 'latest_bill_dtm', 'start_dat', 'end_dat', 'latest_effective_dtm' => $this->formatDate($value),
            'latest_bill_mny', 'payments_value', 'new_arrears_value', 'new_arrears_secondary_value' => $value !== null ? number_format((float) $value, 2, '.', '') : null,
            'credit_score' => $value !== null ? number_format((float) $value, 2, '.', '') : null,
            'exclusion_reason' => $row->excluded ? $value : null,
            default => $value,
        };
    }

    private function formatDate(mixed $value): ?string
    {
        if (! $value) {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        $timestamp = strtotime((string) $value);

        return $timestamp ? date('Y-m-d', $timestamp) : (string) $value;
    }

    private function truncateSheetTitle(string $title): string
    {
        $safe = trim($title) !== '' ? trim($title) : 'Sheet';
        $length = 31;

        if (function_exists('mb_substr')) {
            return mb_substr($safe, 0, $length);
        }

        return substr($safe, 0, $length);
    }
}
