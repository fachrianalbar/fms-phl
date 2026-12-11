<?php

namespace App\Exports;

use App\Models\Master\Customer;
use App\Models\Master\FleetCompany;
use App\Models\Operational\Order;
use App\Services\Report\OverallReportService;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;

class OverallReportExport implements FromView, ShouldAutoSize, WithColumnFormatting
{
    use Exportable;

    public function columnFormats(): array
    {
        return [
            'J' => '#,##0.##',
            'K' => '#,##0',
            'L' => '#,##0',
            'M' => '#,##0',
            'N' => '#,##0',
            'O' => '#,##0',
            'Q' => '#,##0',
            'U' => '#,##0',
            'X' => '#,##0.##',
            'Y' => '#,##0',
            'Z' => '#,##0',
            'AA' => '#,##0',
            'AB' => '#,##0',
            'AE' => '#,##0',
            'AH' => '#,##0',
        ];
    }

    /**
     * @param  array{startDate: ?string, endDate: ?string, customerCode: ?string, fleetCompanyCode: ?string, factoryStatus: ?string, vendorStatus: ?string}  $filters
     */
    public function __construct(protected array $filters, protected string $search = '') {}

    public function view(): View
    {
        $service = app(OverallReportService::class);
        $query = $service->filteredQuery($this->filters);
        $service->applySearch($query, $this->search);

        $rows = $query
            ->orderByDesc('order.orderDate')
            ->orderByDesc('order.created_at')
            ->get()
            ->map(fn (Order $o) => $service->buildRow($o));

        $customerName = $this->filters['customerCode']
            ? Customer::query()->where('code', $this->filters['customerCode'])->value('name')
            : null;
        $fleetCompanyName = $this->filters['fleetCompanyCode']
            ? FleetCompany::query()->where('code', $this->filters['fleetCompanyCode'])->value('name')
            : null;

        return view('report.overall.report.overall-excel')
            ->with('rows', $rows)
            ->with('totals', $service->sumRows($rows))
            ->with('customerName', $customerName)
            ->with('fleetCompanyName', $fleetCompanyName)
            ->with('startDate', $this->filters['startDate'])
            ->with('endDate', $this->filters['endDate'])
            ->with('factoryStatus', $this->filters['factoryStatus'])
            ->with('vendorStatus', $this->filters['vendorStatus'])
            ->with('search', $this->search)
            ->with('totalRows', $rows->count());
    }
}
