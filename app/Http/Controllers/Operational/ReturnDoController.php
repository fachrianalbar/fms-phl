<?php

namespace App\Http\Controllers\Operational;

use App\Exports\ReturnDoReport;
use App\Http\Controllers\Controller;
use App\Models\Data\Route;
use App\Models\Master\CostComponent;
use App\Models\Operational\CustomerDetailOrder;
use App\Models\Operational\Order;
use App\Models\Operational\OrderCost;
use App\Models\Operational\OrderDriverSalary;
use App\Services\Operational\OrderDriverSalaryService;
use App\Services\Master\CustomerService;
use App\Services\Master\EmployeeService;
use App\Services\Master\FleetService;
use App\Services\Master\FleetTypeService;
use App\Services\Master\MaterialService;
use App\Services\Master\OrderTypeService;
use App\Services\Master\RouteTypeService;
use App\Services\Master\UnitService;
use App\Services\MenuService;
use App\Services\Operational\NotReturnDoService;
use App\Services\Operational\ReturnDoService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Facades\Excel;
use Mpdf\Mpdf;
use Yajra\DataTables\DataTables;

class ReturnDoController extends Controller
{
    protected $service;

    protected $title;

    protected $view;

    protected $menuSvc;

    protected $customerSvc;

    protected $driverSvc;

    protected $fleetSvc;

    public function __construct(
        ReturnDoService $returnDoService,
        MenuService $menuSvc,
        CustomerService $customerSvc,
        EmployeeService $driverSvc,
        FleetService $fleetSvc
    ) {
        $this->service = $returnDoService;
        $this->menuSvc = $menuSvc->getByName('Return Do');
        $this->title = (Auth::user()?->languange ?? 'id') === 'en'
            ? ($this->menuSvc?->name ?? 'Return Do')
            : ($this->menuSvc?->nama ?? 'Return Do');
        $this->view = 'operational.return-do.';
        $this->customerSvc = $customerSvc;
        $this->driverSvc = $driverSvc;
        $this->fleetSvc = $fleetSvc;
    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $customer = $this->customerSvc->findAll();
        $driver = $this->driverSvc->findAll();
        $fleet = $this->fleetSvc->findAll();

        $existingPlates = Order::whereIn('status', [4, 5])
            ->whereNotNull('plateNumber')
            ->where('plateNumber', '!=', '')
            ->distinct()
            ->pluck('plateNumber')
            ->toArray();
        $fleetPlates = $fleet->pluck('plateNumber')->toArray();
        $missingPlates = array_diff($existingPlates, $fleetPlates);
        foreach ($missingPlates as $missingPlate) {
            $fleet->push((object) ['plateNumber' => $missingPlate, 'code' => null]);
        }

        return view($this->view.'index')
            ->with('view', $this->view)
            ->with('title', $this->title)
            ->with('customer', $customer)
            ->with('driver', $driver)
            ->with('fleet', $fleet);
    }

    public function exportExcel(Request $request)
    {
        return Excel::download(
            new ReturnDoReport($request, $this->service),
            'Return-DO-Report-'.now()->format('YmdHis').'.xlsx'
        );
    }

    public function exportPdf(Request $request)
    {
        $orders = $this->service->datatable($request)->get();

        $tempDir = storage_path('app/mpdf-temp');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }

        $mpdf = new Mpdf([
            'orientation' => 'L',
            'format' => 'A4',
            'tempDir' => $tempDir,
            'default_font' => 'sans-serif',
        ]);

        $mpdf->WriteHTML(view('operational.return-do.report.return-do-pdf', [
            'orders' => $orders,
            'title' => $this->title,
            'filterSummary' => $this->buildFilterSummary($request),
            'printedAt' => now(),
        ])->render());

        return response($mpdf->Output('', 'S'))
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'inline; filename="Return-DO-Report-'.now()->format('YmdHis').'.pdf"');
    }

    private function buildFilterSummary(Request $request): array
    {
        $summary = [];

        if ($request->filled('startDate') || $request->filled('endDate')) {
            $start = $request->filled('startDate') ? Carbon::parse($request->startDate)->format('d-m-Y') : 'Awal';
            $end = $request->filled('endDate') ? Carbon::parse($request->endDate)->format('d-m-Y') : 'Sekarang';
            $summary[] = 'Periode Order: '.$start.' s/d '.$end;
        }
        if ($request->filled('customerName')) {
            $summary[] = 'Customer: '.$request->customerName;
        }
        if ($request->filled('plateNumber')) {
            $summary[] = 'No. Polisi: '.$request->plateNumber;
        }
        if ($request->filled('driverName')) {
            $summary[] = 'Supir: '.$request->driverName;
        }
        if ($request->filled('invoiceStatus')) {
            $statusLabel = match ($request->invoiceStatus) {
                'uninvoiced' => 'Belum Ada Faktur',
                'invoiced' => 'Sudah Ada Faktur',
                'no_invoice' => 'Tanpa Faktur (Non-DO)',
                default => $request->invoiceStatus,
            };
            $summary[] = 'Status Faktur: '.$statusLabel;
        }

        return $summary;
    }

    public function cancelDo(Request $request)
    {
        $selectedOrders = json_decode($request->input('selectedOrders'), true);

        try {
            DB::beginTransaction();

            Order::whereIn('code', $selectedOrders)->update([
                'status' => 3,
                'returnDate' => null,
                'returnDescription' => null,
            ]);

            DB::commit();

            return redirect()->back()->with('success', 'Data was save succesfully');
        } catch (\Throwable $th) {
            DB::rollback();

            return redirect()->back()->with('fail', 'Line : '.$th->getLine().'<br>'.$th->getMessage());
        }
    }

    public function datatable(Request $request)
    {
        if ($request->ajax()) {
            $data = $this->service->datatable($request);

            return Datatables::of($data)
                ->addIndexColumn()
                ->addColumn('invoiceNumber', function ($row) {
                    $invoice = $row->invoiceDetail->invoice ?? null;
                    if ($invoice && ! empty($invoice->invoiceNumber)) {
                        return '<span class="badge bg-success-subtle text-success border border-success-subtle font-monospace"><i class="mdi mdi-receipt me-1"></i>' . e($invoice->invoiceNumber) . '</span>';
                    }

                    // Customer isDo = 0 (langsung cetak) memang tidak memakai faktur —
                    // pembayarannya ditangani menu Pembayaran Langsung.
                    if ((int) ($row->customer->isDo ?? 1) === 0) {
                        return '<span class="badge bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle"><i class="mdi mdi-file-cancel-outline me-1"></i>Tanpa Faktur</span>';
                    }

                    return '<span class="badge bg-danger-subtle text-danger border border-danger-subtle"><i class="mdi mdi-alert-circle-outline me-1"></i>Belum Ada Invoice</span>';
                })
                ->filterColumn('invoiceNumber', function ($query, $keyword) {
                    if (stripos($keyword, 'tanpa') !== false) {
                        // Tanpa faktur = customer non-DO yang belum punya faktur sama sekali
                        $query->whereDoesntHave('invoiceDetail.invoice')
                            ->whereHas('customer', function ($q) {
                                $q->where('isDo', 0);
                            });
                    } elseif (stripos($keyword, 'belum') !== false) {
                        // Belum ada faktur = customer yang seharusnya difaktur (isDo = 1)
                        $query->whereDoesntHave('invoiceDetail.invoice')
                            ->whereHas('customer', function ($q) {
                                $q->where('isDo', 1);
                            });
                    } else {
                        $query->whereHas('invoiceDetail.invoice', function ($q) use ($keyword) {
                            $q->where('invoiceNumber', 'like', "%{$keyword}%");
                        });
                    }
                })
                ->editColumn('orderDate', function ($row) {
                    return Carbon::parse($row->orderDate)->format('d-m-Y');
                })
                ->editColumn('fleet.plateNumber', function ($row) {
                    return $row->plateNumber ?: ($row->fleet->plateNumber ?? '');
                })
                ->filterColumn('fleet.plateNumber', function ($query, $keyword) {
                    $query->where(function ($q) use ($keyword) {
                        $q->where('order.plateNumber', 'like', "%{$keyword}%")
                            ->orWhereHas('fleet', function ($fq) use ($keyword) {
                                $fq->where('plateNumber', 'like', "%{$keyword}%");
                            });
                    });
                })
                ->editColumn('customer.name', function ($row) {
                    $customer = '';

                    if (isset($row->customer->name)) {
                        $customer = $row->customer->name;
                    }

                    return $customer;
                })

                ->editColumn('route.originLocation.name', function ($row) {
                    $origin = '';

                    if (isset($row->route->originLocation->name)) {
                        $origin = $row->route->originLocation->name;
                    }

                    return $origin;
                })
                ->editColumn('route.destinationLocation.name', function ($row) {
                    $destination = '';

                    if (isset($row->route->destinationLocation->name)) {
                        $destination = $row->route->destinationLocation->name;
                    }

                    return $destination;
                })

                ->editColumn('driver.name', function ($row) {
                    return $row->driverName ?: ($row->driver->name ?? '');
                })
                ->filterColumn('driver.name', function ($query, $keyword) {
                    $query->where(function ($q) use ($keyword) {
                        $q->where('order.driverName', 'like', "%{$keyword}%")
                            ->orWhereHas('driver', function ($driver) use ($keyword) {
                                $driver->where('name', 'like', "%{$keyword}%");
                            });
                    });
                })

                ->editColumn('returnDate', function ($row) {
                    // $returnDate = '';

                    // if (isset($row->returnDate)) {
                    //     $returnDate = Carbon::parse($row->returnDate)->format('d-m-Y H:i ');
                    // }

                    return $row->returnDate;
                })

                ->addColumn('orderType', function ($row) {
                    // Determine order type from fleet's company.type
                    $type = '';

                    if (isset($row->fleet->company->type)) {
                        $isExternal = strtolower($row->fleet->company->type) === 'external';
                        $type = $isExternal ? 'External' : 'Internal';
                    } elseif (isset($row->orderType->name)) {
                        $type = $row->orderType->name;
                    } elseif ($row->orderTypeCode) {
                        $type = $row->orderTypeCode == 'Ext' ? 'External' : ($row->orderTypeCode == 'Int' ? 'Internal' : $row->orderTypeCode);
                    }

                    return $type;
                })

                ->addColumn('action', function ($row) {
                    $editBtn = '<a href="' . route('operational.return-do.edit-order', $row->code) . '" class="btn btn-sm btn-primary me-1" title="Edit"><i class="mdi mdi-pencil"></i></a>';
                    $rollbackBtn = '<button type="button" class="btn btn-sm btn-warning rollback-btn" title="Rollback Status" data-id="' . $row->id . '" data-shipment="' . $row->shipmentNumber . '"><i class="mdi mdi-undo"></i></button>';
                    return $editBtn . $rollbackBtn;
                })
                ->addColumn('detail', function ($row) {
                    $onChargeCosts = $row->onChargeCost;
                    $buttons = '';

                    // Filter only costs that actually have a costComponent relation
                    $validCosts = collect([]);
                    if ($onChargeCosts && $onChargeCosts->count() > 0) {
                        $validCosts = $onChargeCosts->filter(function ($cost) {
                            return isset($cost->costComponent) && ! is_null($cost->costComponent->name);
                        });
                    }

                    if ($validCosts->count() > 0) {
                        $costsData = $validCosts->map(function ($cost) {
                            return [
                                'component' => $cost->costComponent->name ?? '-',
                                'nominal' => 'Rp '.number_format($cost->nominal, 0, ',', '.'),
                            ];
                        })->toArray();

                        $costsJson = htmlspecialchars(json_encode($costsData), ENT_QUOTES, 'UTF-8');
                        $buttons .= '<button type="button" class="btn btn-sm btn-outline-success btn-detail-cost me-2" data-costs="'.$costsJson.'" data-shipment="'.$row->shipmentNumber.'" title="Lihat detail biaya">
                            <i class="mdi mdi-cash-multiple me-1"></i> Biaya
                        </button>';
                    }

                    // Cek apakah ada file yang diupload
                    $filesCount = \App\Models\OrderDetail::where('order_id', $row->id)
                        ->where('type', 'surat_jalan')
                        ->count();

                    if ($filesCount > 0) {
                        $buttons .= '<button type="button" class="btn btn-sm btn-outline-info btn-view-files" data-order-id="'.$row->id.'" data-order-code="'.$row->code.'" title="Lihat File Surat Jalan">
                            <i class="mdi mdi-file-image-multiple me-1"></i> File ('.$filesCount.')
                        </button>';
                    }

                    return $buttons ?: '-';
                })
                ->rawColumns(['action', 'detail', 'invoiceNumber', 'route.originLocation.name', 'customer.name', 'driver.name', 'orderType', 'returnDate', 'route.destinationLocation.name', 'orderDate',  'fleet.plateNumber'])
                ->toJson();
        }
    }

    /**
     * Get uploaded files for specific order
     */
    public function getOrderFiles($orderId)
    {
        $files = \App\Models\OrderDetail::where('order_id', $orderId)
            ->where('type', 'surat_jalan')
            ->orderBy('created_at', 'desc')
            ->get(['id', 'file', 'created_at']);

        return response()->json([
            'success' => true,
            'files' => $files->map(function ($file) {
                return [
                    'id' => $file->id,
                    'url' => asset('storage/'.$file->file),
                    'name' => basename($file->file),
                    'uploaded_at' => $file->created_at->format('d-m-Y H:i'),
                ];
            }),
        ]);
    }

    /**
     * Show the form for editing the specified Return DO order.
     * Completely independent from NotReturnDoController.
     */
    public function editOrder(
        string $code,
        MaterialService $materialSvc,
        CustomerService $customerSvc,
        OrderTypeService $orderTypeSvc,
        RouteTypeService $routeTypeSvc,
        FleetTypeService $fleetTypeSvc,
        EmployeeService $employeeSvc,
        FleetService $fleetSvc,
        UnitService $unitSvc
    ) {
        $data = Order::with([
            'fleet.company',
            'customer',
            'driver',
            'route',
            'orderMaterial.material',
            'orderMaterial.unit',
            'invoiceDetail.invoice.payments',
            'invoiceDetail.invoice.claims',
        ])->where('code', $code)->firstOrFail();

        $material  = $materialSvc->findAll();
        $customer  = $customerSvc->findAll();
        $orderType = $orderTypeSvc->findAll();
        $routeType = $routeTypeSvc->findAll();
        $fleetType = $fleetTypeSvc->findAll();
        $driver    = $employeeSvc->findAll();
        $fleets    = $fleetSvc->findAll();
        if ($data->fleetCode && ! $fleets->where('code', $data->fleetCode)->first()) {
            $currentFleet = Fleet::withTrashed()->with('company')->where('code', $data->fleetCode)->first();
            if ($currentFleet) {
                $fleets->push($currentFleet);
            }
        }
        $route     = Route::get();
        $cost      = OrderCost::where('orderCode', $data->code)->get();
        $component = CostComponent::get();
        $unit      = $unitSvc->findAll();
        $customerDetailOrder = CustomerDetailOrder::where('orderCode', $data->code)->with(['customerDetail'])->get();

        return view('operational.return-do.edit-order')
            ->with('view', $this->view)
            ->with('title', $this->title)
            ->with('data', $data)
            ->with('material', $material)
            ->with('customer', $customer)
            ->with('orderType', $orderType)
            ->with('routeType', $routeType)
            ->with('fleetType', $fleetType)
            ->with('driver', $driver)
            ->with('fleets', $fleets)
            ->with('route', $route)
            ->with('cost', $cost)
            ->with('component', $component)
            ->with('customerDetailOrder', $customerDetailOrder)
            ->with('pphOnChargeLocked', $data->isPphOnChargeLocked())
            ->with('linkedInvoice', $data->invoiceDetail?->invoice)
            ->with('unit', $unit);
    }

    /**
     * Update the specified Return DO order.
     * Completely independent from NotReturnDoController.
     * - No confirm_return logic (always stays as Return DO status=4)
     * - Redirects back to return-do index after save
     */
    public function updateOrder(Request $request, string $code, NotReturnDoService $notReturnDoSvc)
    {
        $data = Order::where('code', $code)->firstOrFail();
        $isAjaxRequest = $request->ajax() || $request->wantsJson();

        $validator = Validator::make($request->all(), [
            'fleetCode'  => 'required',
            'orderDate'  => 'required|date',
            'routeData'  => 'required',
        ]);

        if ($validator->fails()) {
            if ($isAjaxRequest) {
                return response()->json([
                    'success' => false,
                    'message' => $validator->errors()->first(),
                    'errors'  => $validator->errors(),
                ], 422);
            }
            return redirect()->back()->withErrors($validator)->withInput();
        }

        try {
            DB::beginTransaction();

            // Reuse the NotReturnDoService updateOrder logic (handles costs, fleet, route amount etc.)
            $notReturnDoSvc->updateOrder($request, $data->id, $this->title);

            // Update return info (pertahankan status 5 bila order sudah difaktur)
            $returnDate = $request->returnDate ? $request->returnDate : $data->returnDate;
            $returnDescription = $request->returnDescription ?? $data->returnDescription;

            Order::where('code', $code)->update([
                'status' => (int) $data->status === 5 ? 5 : 4,
                'returnDate' => $returnDate,
                'returnDescription' => $returnDescription,
            ]);

            // Handle surat jalan file upload if files exist
            if ($request->hasFile('suratJalanFiles')) {
                $uploadRequest = new Request();
                $uploadRequest->files->set('files', $request->file('suratJalanFiles'));
                $notReturnDoSvc->uploadSuratJalan($uploadRequest, $code);
            }

            DB::commit();

            $redirectUrl    = route('operational.return-do.index');
            $successMessage = 'Order Return DO berhasil diperbarui';

            if ($isAjaxRequest) {
                return response()->json([
                    'success'      => true,
                    'message'      => $successMessage,
                    'redirect_url' => $redirectUrl,
                ]);
            }

            return redirect()->to($redirectUrl)->with('success', $successMessage);
        } catch (\Throwable $th) {
            DB::rollback();

            if ($isAjaxRequest) {
                return response()->json([
                    'success' => false,
                    'message' => 'Error: ' . $th->getMessage(),
                ], 500);
            }

            return redirect()->back()->with('error', 'Error: ' . $th->getMessage())->withInput();
        }
    }

    /**
     * Rollback order status from Return DO (status 4) back to Not Return DO (status 3).
     */
    public function rollbackStatus(string $id)
    {
        $data = $this->service->getById($id);

        if (! $data) {
            return redirect()->route('operational.return-do.index')->with('fail', 'Data not found');
        }

        $this->service->rollbackStatus($id);

        return redirect()->route('operational.return-do.index')->with('success', 'Status berhasil di-rollback ke Not Return DO');
    }

    /**
     * Sync driver salary data from all Return DO orders to order_driver_salary table.
     * Only accessible by Super Admin (SPRADMIN, SPRUSER).
     */
    public function syncDriverSalary(Request $request)
    {
        if (! in_array(Auth::user()->roleCode, ['SPRADMIN', 'SPRUSER'])) {
            if ($request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized action. Hanya Super Admin yang diizinkan.',
                ], 403);
            }
            abort(403, 'Unauthorized action.');
        }

        try {
            DB::beginTransaction();

            $orders = Order::whereIn('status', [4, 5])
                ->with(['driver', 'cost.costComponent'])
                ->get();

            $orderCount = 0;

            foreach ($orders as $order) {
                $driverId = $order->driver?->id;
                if (! $driverId && $order->driverCode) {
                    $driverId = Employee::where('code', $order->driverCode)->value('id');
                }

                if (! $driverId) {
                    continue;
                }

                $hasSalaryCosts = $order->cost->contains(function ($c) {
                    return $c->costComponent && ($c->costComponent->type === 'salary' || stripos($c->costComponent->name, 'gaji') !== false);
                });

                if ($hasSalaryCosts) {
                    $orderCount++;
                }

                OrderDriverSalaryService::syncForOrder($order);
            }

            $syncedCount = OrderDriverSalary::count();

            DB::commit();

            $message = "Berhasil mensinkronisasi {$syncedCount} komponen gaji supir dari {$orderCount} order.";

            if ($request->ajax()) {
                return response()->json([
                    'success'      => true,
                    'message'      => $message,
                    'synced_count' => $syncedCount,
                    'order_count'  => $orderCount,
                ]);
            }

            return redirect()->route('operational.return-do.index')->with('success', $message);
        } catch (\Throwable $th) {
            DB::rollback();

            if ($request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Gagal sinkronisasi data: ' . $th->getMessage(),
                ], 500);
            }

            return redirect()->route('operational.return-do.index')->with('fail', 'Gagal sinkronisasi data: ' . $th->getMessage());
        }
    }
}
