<?php

namespace App\Http\Controllers\Data;

use App\Enums\CostComponentType;
use App\Exports\RouteExport;
use App\Helpers\FilterHelper;
use App\Http\Controllers\Controller;
use App\Models\Data\Route;
use App\Models\Data\RoutePriceExternal;
use App\Models\Master\FleetCompany;
use App\Services\Data\RouteService;
use App\Services\Master\CostComponentService;
use App\Services\Master\CustomerService;
use App\Services\Master\FleetTypeService;
use App\Services\Master\LocationService;
use App\Services\Master\MaterialService;
use App\Services\Master\RouteTypeService;
use App\Services\MenuService;
use App\Traits\RendersPdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Facades\Excel;
use Yajra\DataTables\DataTables;

class RouteController extends Controller
{
    use RendersPdf;
    protected $service;

    protected $title;

    protected $view;

    protected $menuSvc;

    protected $customerSvc;

    protected $locationSvc;

    protected $fleetTypeSvc;

    protected $costComponentSvc;

    protected $routeTypeSvc;

    protected $materialSvc;

    public function __construct(
        RouteService $routeSvc,
        CustomerService $customerSvc,
        LocationService $locationSvc,
        FleetTypeService $fleetTypeSvc,
        CostComponentService $costComponentSvc,
        RouteTypeService $routeTypeSvc,
        MaterialService $materialSvc,
        MenuService $menuSvc
    ) {
        $this->service = $routeSvc;
        $this->menuSvc = $menuSvc->getByName('Route');
        $this->title = (Auth::user()?->languange ?? 'id') === 'en'
            ? ($this->menuSvc?->name ?? 'Route')
            : ($this->menuSvc?->nama ?? 'Route');
        $this->view = 'data.route.';
        $this->customerSvc = $customerSvc;
        $this->locationSvc = $locationSvc;
        $this->fleetTypeSvc = $fleetTypeSvc;
        $this->costComponentSvc = $costComponentSvc;
        $this->routeTypeSvc = $routeTypeSvc;
        $this->materialSvc = $materialSvc;
    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $customer = $this->customerSvc->findAll();
        $location = $this->locationSvc->findAll();
        $fleetType = $this->fleetTypeSvc->findAll();
        $routeType = $this->routeTypeSvc->findAll();

        return view($this->view . 'index')
            ->with('view', $this->view)
            ->with('title', $this->title)
            ->with('customer', $customer)
            ->with('location', $location)
            ->with('fleetType', $fleetType)
            ->with('routeType', $routeType);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        $customer = $this->customerSvc->findAll();
        $type = $this->fleetTypeSvc->findAll();
        $routeType = $this->routeTypeSvc->findAll();
        $location = $this->locationSvc->findAll();
        $material = $this->materialSvc->findAll();

        return view($this->view . 'create')
            ->with('view', $this->view)
            ->with('title', $this->title)
            ->with('customer', $customer)
            ->with('location', $location)
            ->with('routeType', $routeType)
            ->with('material', $material)
            ->with('type', $type);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|array|min:1',
            'name.*' => 'required|string',
            'customerCode' => 'required|array|min:1',
            'customerCode.*' => 'required|string',
            'originLocationCode' => 'required|array|min:1',
            'originLocationCode.*' => 'required|string',
            'destinationLocationCode' => 'required|array|min:1',
            'destinationLocationCode.*' => 'required|string',
            'routeTypeCode' => 'required|array|min:1',
            'routeTypeCode.*' => 'required|string',
            'price' => 'required|array|min:1',
            'price.*' => 'required|numeric|min:0',
            'personalVendorPrice' => 'required|array|min:1',
            'personalVendorPrice.*' => 'required|numeric|min:0',
            'materialCode' => 'nullable|array',
            'materialCode.*' => 'nullable|string|exists:material,code',
        ]);
        if ($validator->fails()) {
            return redirect()->back()->withInput()->with('fail', $validator->errors()->all()[0]);
        }

        $originLocations = (array) $request->originLocationCode;
        $destinationLocations = (array) $request->destinationLocationCode;
        foreach ($originLocations as $index => $originLocation) {
            if (($destinationLocations[$index] ?? null) === $originLocation) {
                return redirect()->back()->withInput()->with('fail', 'Origin and destination location cannot be same');
            }
        }

        try {
            DB::beginTransaction();

            $this->service->store($request, $this->title);

            DB::commit();

            return redirect()->route($this->view . 'index')->with('success', $this->title . ' ' . __('general.data_was_save_successfully'));
        } catch (\Throwable $th) {
            DB::rollback();

            return redirect()->back()->withInput()->with('fail', 'Line : ' . $th->getLine() . '<br>' . $th->getMessage());
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        $data = $this->service->getById($id);

        if (! $data) {
            return redirect()->route($this->view . 'index')->with('fail', 'Data not found');
        }

        $customer = $this->customerSvc->findAll();
        $type = $this->fleetTypeSvc->findAll();
        // $location = $this->locationSvc->getByCustomer($data->customerCode);
        $location = $this->locationSvc->findAll();
        $component = $this->costComponentSvc->findAll();
        $routeType = $this->routeTypeSvc->findAll();
        $material = $this->materialSvc->findAll();

        return view($this->view . 'edit')
            ->with('view', $this->view)
            ->with('title', $this->title)
            ->with('customer', $customer)
            ->with('type', $type)
            ->with('location', $location)
            ->with('component', $component)
            ->with('material', $material)
            ->with('routeType', $routeType)
            ->with('componentType', CostComponentType::cases())
            ->with('data', $data);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        if ($request->page == 'cost-component') {
            $this->costComponentSvc->store($request, 'Cost Component');

            return redirect()->route($this->view . 'edit', $id)->with('success', 'Data was saved successfully');
        }

        $validator = Validator::make($request->all(), [
            // 'name' => 'required',
            'customerCode' => 'required',
            'originLocationCode' => 'required',
            'destinationLocationCode' => 'required',
            // 'fleetTypeCode' => 'required',
            'price' => 'required|numeric|min:0',
            'personalVendorPrice' => 'required|numeric|min:0|lte:price',
            'materialCode' => 'nullable|string|exists:material,code',
        ]);

        if ($validator->fails()) {
            return redirect()->route($this->view . 'index')->with('fail', $validator->errors()->all()[0]);
        }

        if ($request->originLocationCode === $request->destinationLocationCode) {
            return redirect()->route($this->view . 'index')->with('fail', 'Origin and destination location cannot be same');
        }

        try {
            DB::beginTransaction();

            $this->service->update($request, $id, $this->title);

            DB::commit();

            return redirect()->route($this->view . 'index')->with('success', $this->title . ' ' . __('general.data_was_update_succesfully'));
        } catch (\Throwable $th) {
            DB::rollback();

            return redirect()->route($this->view . 'index')->with('fail', 'Line : ' . $th->getLine() . '<br>' . $th->getMessage());
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        $this->service->destroy($id, $this->title);

        return redirect()->route($this->view . 'index')->with('success', 'Delete Data Success');
    }

    public function bulkDestroy(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ids' => 'required|array|min:1',
            'ids.*' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $ids = array_values(array_unique($request->input('ids', [])));
        $routes = Route::query()->whereIn('id', $ids)->get();

        if ($routes->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Data route tidak ditemukan.',
            ], 404);
        }

        try {
            DB::beginTransaction();

            foreach ($routes as $route) {
                $this->service->destroy($route->id, $this->title);
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => $routes->count() . ' data route berhasil dihapus.',
            ]);
        } catch (\Throwable $th) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Line : ' . $th->getLine() . '<br>' . $th->getMessage(),
            ], 500);
        }
    }

    public function datatable(Request $request)
    {
        if ($request->ajax()) {
            $data = $this->buildFilteredQuery($request);

            return DataTables::of($data)
                ->addIndexColumn()
                ->addColumn('checkbox', function ($row) {
                    return '<input type="checkbox" class="form-check-input route-checkbox" value="' . $row->id . '">';
                })
                ->editColumn('price', function ($row) {
                    return 'Rp ' . number_format($row->price, 2, ',', '.');
                })
                ->editColumn('personalVendorPrice', function ($row) {
                    return 'Rp ' . number_format($row->personalVendorPrice, 2, ',', '.');
                })
                ->editColumn('customer.name', function ($row) {
                    return $row->customer ? $row->customer->name : '';
                })
                ->editColumn('description', function ($row) {
                    return $row->material_label ?: '-';
                })
                ->filterColumn('description', function ($query, $keyword) {
                    $query->where(function ($q) use ($keyword) {
                        $q->where('route.description', 'like', "%{$keyword}%")
                            ->orWhereHas('material', fn ($m) => $m->where('name', 'like', "%{$keyword}%"));
                    });
                })
                ->addColumn('action', function ($row) {
                    $btn = '<div class="d-inline-flex gap-1 flex-wrap">
                        <a href="' . route($this->view . 'edit', $row->id) . '"
                           class="btn btn-sm btn-warning"
                           data-bs-toggle="tooltip" title="Edit">
                            Edit
                        </a>
                        <button type="button"
                           class="btn btn-sm btn-primary btn-show-vendor-price"
                           data-route-id="' . $row->id . '"
                           data-route-name="' . e($row->name) . '">
                            Detail Harga Vendor
                        </button>
                    </div>';

                    return $btn;
                })
                ->rawColumns(['checkbox', 'action', 'price', 'personalVendorPrice', 'customer.name'])
                ->toJson();
        }
    }

    public function showVendorPrices(string $id)
    {
        $route = Route::query()
            ->with([
                'customer:code,name',
                'originLocation:code,name',
                'destinationLocation:code,name',
            ])
            ->select('id', 'name', 'customerCode', 'originLocationCode', 'destinationLocationCode', 'price', 'personalVendorPrice')
            ->find($id);

        if (! $route) {
            return response()->json([
                'success' => false,
                'message' => 'Route tidak ditemukan.',
            ], 404);
        }

        $fleetCompanies = FleetCompany::query()
            ->whereRaw("LOWER(TRIM(COALESCE(type, ''))) = ?", ['external'])
            ->orderBy('name')
            ->get(['id', 'name']);

        $rows = RoutePriceExternal::query()
            ->where('route_id', $id)
            ->whereIn('fleet_company_id', $fleetCompanies->pluck('id')->toArray())
            ->with(['fleetCompany:id,name'])
            ->get(['fleet_company_id', 'amount'])
            ->map(function ($price) {
                return [
                    'fleet_company_id' => $price->fleet_company_id,
                    'fleet_company_name' => optional($price->fleetCompany)->name,
                    'amount' => (float) $price->amount,
                ];
            })
            ->values();

        $vendors = $fleetCompanies->map(function ($company) {
            return [
                'id' => $company->id,
                'name' => $company->name,
            ];
        })->values();

        return response()->json([
            'success' => true,
            'data' => [
                'route' => [
                    'id' => $route->id,
                    'name' => $route->name,
                    'customer_name' => optional($route->customer)->name,
                    'origin_name' => optional($route->originLocation)->name,
                    'destination_name' => optional($route->destinationLocation)->name,
                    'price' => $route->price,
                    'personal_vendor_price' => $route->personalVendorPrice,
                ],
                'vendors' => $vendors,
                'rows' => $rows,
            ],
        ]);
    }

    public function saveVendorPrices(Request $request, string $id)
    {
        $route = Route::query()->select('id')->find($id);

        if (! $route) {
            return response()->json([
                'success' => false,
                'message' => 'Route tidak ditemukan.',
            ], 404);
        }

        $fleetCompanyIds = FleetCompany::query()
            ->whereRaw("LOWER(TRIM(COALESCE(type, ''))) = ?", ['external'])
            ->pluck('id')
            ->toArray();

        $validator = Validator::make($request->all(), [
            'rows' => 'nullable|array',
            'rows.*.fleet_company_id' => 'required|string|distinct|in:' . implode(',', $fleetCompanyIds),
            'rows.*.amount' => 'required|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        try {
            DB::beginTransaction();

            RoutePriceExternal::query()
                ->where('route_id', $id)
                ->whereIn('fleet_company_id', $fleetCompanyIds)
                ->delete();

            foreach ((array) $request->input('rows', []) as $row) {
                RoutePriceExternal::query()->create([
                    'route_id' => $id,
                    'fleet_company_id' => $row['fleet_company_id'],
                    'amount' => round((float) $row['amount'], 2),
                ]);
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Harga vendor berhasil disimpan.',
            ]);
        } catch (\Throwable $th) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => $th->getMessage(),
            ], 500);
        }
    }

    public function bulkUpdatePrice(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ids' => 'required|array|min:1',
            'type' => 'required|in:increase,decrease',
            'percentage' => 'required|numeric|min:0.01' . ($request->type === 'decrease' ? '|max:100' : ''),
            'targets' => 'required|array|min:1',
            'targets.*' => 'in:price,vendorPrice,personalVendorPrice',
        ], [
            'percentage.max' => 'Persentase penurunan tidak boleh lebih dari 100% agar harga tidak menjadi negatif.'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
            ]);
        }

        try {
            DB::beginTransaction();

            $this->service->bulkUpdatePrice($request, $this->title);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Harga berhasil diperbarui.',
            ]);
        } catch (\Throwable $th) {
            DB::rollback();

            return response()->json([
                'success' => false,
                'message' => $th->getMessage(),
            ]);
        }
    }

    public function locationByCustomer($code)
    {
        $customer = $this->customerSvc->getByCode($code);

        return $this->locationSvc->getByCustomer($customer->code);
    }

    public function getCostComponentPrice($code)
    {
        $costComponent = $this->costComponentSvc->getByCode($code);

        if ($costComponent) {
            return response()->json([
                'success' => true,
                'price' => $costComponent->price,
            ]);
        }

        return response()->json([
            'success' => false,
            'price' => 0,
        ]);
    }

    public function exportExcel(Request $request)
    {
        return Excel::download(
            new RouteExport($this->buildFilteredQuery($request)),
            'Data-Rute-'.now()->format('YmdHis').'.xlsx'
        );
    }

    public function exportPdf(Request $request)
    {
        $rows = $this->buildFilteredQuery($request)->get();

        $filterSummary = [];
        foreach ([
            'customerName' => 'Customer',
            'origin' => 'Asal',
            'destination' => 'Tujuan',
            'fleetTypeName' => 'Tipe Armada',
            'routeTypeName' => 'Tipe Muatan',
        ] as $key => $label) {
            if ($request->filled($key)) {
                $filterSummary[] = $label.': '.$request->input($key);
            }
        }

        return $this->renderPdfResponse(
            $this->view.'report.route-pdf',
            [
                'rows' => $rows,
                'title' => 'Laporan Data Rute',
                'filterSummary' => $filterSummary,
                'printedAt' => now(),
            ],
            'Data-Rute-'.now()->format('YmdHis').'.pdf',
            'L'
        );
    }

    private function buildFilteredQuery(Request $request)
    {
        $data = $this->service->datatable();

        $filters = [
            'customer_name' => $request->customerName,
            'origin' => $request->origin,
            'destination' => $request->destination,
            'fleetType_name' => $request->fleetTypeName,
            'routeType_name' => $request->routeTypeName,
        ];

        $relations = [
            'customer_name' => 'customer.name',
            'origin' => 'originLocation.name',
            'destination' => 'destinationLocation.name',
            'fleetType_name' => 'fleetType.name',
            'routeType_name' => 'routeType.name',
        ];

        return FilterHelper::applyFilters($data, $filters, $relations);
    }
}
