<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ReportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Live reports. Availability is infrastructure-based (circuits / device
 * reachability / SD-WAN tunnels), NOT access-port interface flapping.
 */
class ReportController extends Controller
{
    /** The report catalogue for the picker: each type + its selectable fields. */
    public function catalog(): JsonResponse
    {
        $reports = [];
        foreach (ReportService::TYPES as $key => $label) {
            $reports[] = [
                'type' => $key,
                'label' => $label,
                'time_scoped' => ! in_array($key, ['device-inventory', 'circuit-contracts', 'site-leases', 'sites-nearby', 'duplicate-macs', 'headerless-packets', 'dia-backup'], true), // snapshots, not windows (dia-backup reads all history)
                'supports_role' => in_array($key, ['device-availability', 'device-inventory'], true),
                // A mileage band, measured from the selected site. The Site filter stops
                // being "narrow to this site" and becomes "measure from this site".
                'supports_radius' => $key === 'sites-nearby',
                'supports_replaced' => $key === 'circuit-availability',
                'supports_moved' => $key === 'duplicate-macs',
                'fields' => ReportService::fieldsFor($key),
            ];
        }

        return response()->json(['reports' => $reports]);
    }

    public function generate(Request $request, string $type): JsonResponse
    {
        $this->assertType($type);
        [$start, $end] = $this->window($request);

        return response()->json(
            (new ReportService)->generate($type, $start, $end, $this->filters($request)) + [
                'from' => $start->toIso8601String(),
                'to' => $end->toIso8601String(),
            ]
        );
    }

    public function export(Request $request, string $type): StreamedResponse
    {
        $this->assertType($type);
        [$start, $end] = $this->window($request);
        $report = (new ReportService)->generate($type, $start, $end, $this->filters($request));

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(substr(preg_replace('/[^A-Za-z0-9 ]/', '', $report['title']), 0, 31) ?: 'Report');

        foreach ($report['columns'] as $i => $col) {
            $sheet->setCellValueExplicit([$i + 1, 1], $col['label'], DataType::TYPE_STRING);
        }
        $sheet->getStyle('A1:'.$sheet->getHighestColumn().'1')->getFont()->setBold(true);

        $r = 2;
        foreach ($report['rows'] as $row) {
            foreach ($report['columns'] as $i => $col) {
                // Explicit string typing = CSV/XLSX formula-injection defence.
                $sheet->setCellValueExplicit([$i + 1, $r], (string) ($row[$col['key']] ?? ''), DataType::TYPE_STRING);
            }
            $r++;
        }
        foreach (range('A', $sheet->getHighestColumn()) as $c) {
            $sheet->getColumnDimension($c)->setAutoSize(true);
        }

        $writer = new Xlsx($spreadsheet);
        $name = 'nodus-'.$type.'-'.now()->format('Ymd').'.xlsx';

        return response()->streamDownload(fn () => $writer->save('php://output'), $name, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function assertType(string $type): void
    {
        abort_unless(array_key_exists($type, ReportService::TYPES), 404, 'Unknown report.');
    }

    /**
     * The report window. A custom from/to must parse (MISC-08: a bad date was an
     * unhandled 500) and is held to the longest preset, 90d (MISC-01: an unbounded one
     * let any viewer force full-history aggregates).
     *
     * @return array{0:CarbonImmutable,1:CarbonImmutable}
     */
    private function window(Request $request): array
    {
        $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);

        $end = $request->filled('to') ? CarbonImmutable::parse($request->query('to')) : CarbonImmutable::now();
        if ($request->filled('from')) {
            $start = CarbonImmutable::parse($request->query('from'));
            if ($start->greaterThan($end)) {
                throw ValidationException::withMessages(['from' => 'The start of the window must be before its end.']);
            }
            if ($end->getTimestamp() - $start->getTimestamp() > 2160 * 3600) {
                throw ValidationException::withMessages(['from' => 'A custom range can span at most 90 days.']);
            }

            return [$start, $end];
        }
        $hours = match ($request->query('range')) {
            '24h' => 24, '7d' => 168, '90d' => 2160, default => 720, // 30d default
        };

        return [$end->subHours($hours), $end];
    }

    private function filters(Request $request): array
    {
        return array_filter([
            'site_id' => $request->query('site_id'),
            'role' => $request->query('role'),
            'fields' => $request->query('fields'),   // array of column keys
            'min_miles' => $request->query('min_miles'),
            'max_miles' => $request->query('max_miles'),
            'stops_per_run' => $request->query('stops_per_run'),
            'min_sites' => $request->query('min_sites'),
            'include_replaced' => $request->boolean('include_replaced') ?: null,
            'include_moved' => $request->boolean('include_moved') ?: null,
        ], fn ($v) => $v !== null && $v !== '');
    }
}
