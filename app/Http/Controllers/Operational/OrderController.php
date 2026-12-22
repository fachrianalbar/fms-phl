<?php

namespace App\Http\Controllers\Operational;

use App\Enums\OrderCostType;
use App\Exports\OrderReport;
use App\Helpers\FilterHelper;
use App\Helpers\GenerateCode;
use App\Http\Controllers\Controller;
use App\Models\Data\Route;
use App\Models\Data\TonaseBonus;
use App\Models\Master\CostComponent;
use App\Models\Master\Customer;
use App\Models\Master\Employee;
use App\Models\Master\Fleet;
use App\Models\Master\Location;
use App\Models\Operational\Order;
use App\Models\Operational\OrderCost;
use App\Services\Operational\OrderCommissionService;
use App\Services\Operational\OrderDriverSalaryService;
use App\Services\CompanySettingService;
use App\Services\Master\CostComponentService;
use App\Services\Master\CustomerService;
use App\Services\Master\EmployeeService;
use App\Services\Master\FleetService;
use App\Services\Master\FleetTypeService;
use App\Services\Master\LocationService;
use App\Services\Master\MaterialService;
use App\Services\Master\OrderTypeService;
use App\Services\Master\RouteTypeService;
use App\Services\Master\UnitService;
use App\Services\MenuService;
use App\Services\Operational\OrderService;
use App\Services\UniqueCodeService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Facades\Excel;
use Mpdf\Mpdf;
use Yajra\DataTables\DataTables;

class OrderController extends Controller
{
    protected $service;

    protected $title;

    protected $view;

    protected $menuSvc;

    protected $materialSvc;

    protected $customerSvc;

    protected $orderTypeSvc;

    protected $routeTypeSvc;

    protected $fleetTypeSvc;

    protected $driverSvc;

    protected $totalPrice;

    protected $fleetSvc;

    protected $locationSvc;

    protected $companySvc;

    protected $costComponentSvc;

    protected $unitSvc;

    public function __construct(
        OrderService $orderSvc,
        MaterialService $materialSvc,
        CustomerService $customerSvc,
        OrderTypeService $orderTypeSvc,
        RouteTypeService $routeTypeSvc,
        FleetTypeService $fleetTypeSvc,
        EmployeeService $driverSvc,
        FleetService $fleetSvc,
        LocationService $locationSvc,
        CompanySettingService $companySvc,
        MenuService $menuSvc,
        CostComponentService $costComponentSvc,
        UnitService $unitSvc

    ) {
        $this->service = $orderSvc;
        $this->menuSvc = $menuSvc->getByName('Order');
        $this->title = (Auth::user()?->languange ?? 'id') === 'en'
            ? ($this->menuSvc?->name ?? 'Order')
            : ($this->menuSvc?->nama ?? 'Order');
        $this->view = 'operational.order.';
        $this->materialSvc = $materialSvc;
        $this->customerSvc = $customerSvc;
        $this->orderTypeSvc = $orderTypeSvc;
        $this->routeTypeSvc = $routeTypeSvc;
        $this->fleetTypeSvc = $fleetTypeSvc;
        $this->driverSvc = $driverSvc;
        $this->fleetSvc = $fleetSvc;
        $this->locationSvc = $locationSvc;
        $this->companySvc = $companySvc;
        $this->routeTypeSvc = $routeTypeSvc;
        $this->costComponentSvc = $costComponentSvc;
        $this->unitSvc = $unitSvc;
        $this->totalPrice = 0;
    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $customer = $this->customerSvc->findAll();
        $fleetType = $this->fleetTypeSvc->findAll();
        $location = $this->locationSvc->findAll();
        $driver = $this->driverSvc->findAll();
        $fleet = $this->fleetSvc->findAll();
        // Merge plate numbers that exist in orders so historical snapshots can always be filtered
        $existingPlates = Order::whereNotNull('plateNumber')->where('plateNumber', '!=', '')->distinct()->pluck('plateNumber')->toArray();
        $fleetPlates = $fleet->pluck('plateNumber')->toArray();
        $missingPlates = array_diff($existingPlates, $fleetPlates);
        foreach ($missingPlates as $missingPlate) {
            $fleet->push((object) ['plateNumber' => $missingPlate, 'code' => null]);
        }
        $orderType = $this->orderTypeSvc->findAll();
        $unit = $this->unitSvc->findAll();

        return view($this->view . 'index')
            ->with('view', $this->view)
            ->with('fleet', $fleet)
            ->with('customer', $customer)
            ->with('driver', $driver)
            ->with('location', $location)
            ->with('fleetType', $fleetType)
            ->with('orderType', $orderType)
            ->with('unit', $unit)
            ->with('title', $this->title);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        $material = $this->materialSvc->findAll();
        $customer = $this->customerSvc->findAll();
        $orderType = $this->orderTypeSvc->findAll();
        $routeType = $this->routeTypeSvc->findAll();
        $fleetType = $this->fleetTypeSvc->findAll();
        $driver = $this->driverSvc->findDriver();
        $fleet = $this->service->getFleet();
        $company = $this->companySvc->findAll();
        $component = CostComponent::get();
        $unit = $this->unitSvc->findAll();

        return view($this->view . 'create')
            ->with('view', $this->view)
            ->with('material', $material)
            ->with('customer', $customer)
            ->with('orderType', $orderType)
            ->with('routeType', $routeType)
            ->with('fleetType', $fleetType)
            ->with('driver', $driver)
            ->with('orderCost', OrderCostType::cases())
            ->with('component', $component)
            ->with('fleet', $fleet)
            ->with('company', $company)
            ->with('unit', $unit)
            ->with('title', $this->title);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        if ($request->page == 'cost-component') {
            $this->costComponentSvc->store($request, 'Cost Component');
            if ($request->ajax()) {
                return response()->json(['message' => 'Data was saved successfully']);
            }
        }

        // dd($request->all());
        $validator = Validator::make($request->all(), [
            'code' => 'required',
            'shipmentNumber' => ['required', 'string', 'max:255'],
            // 'salesOrder' => ['required', Rule::unique('order', 'salesOrder')],
            'orderDate' => 'required|date',
            'routeData' => 'required|exists:route,code',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        try {
            $codes = app(UniqueCodeService::class)->runWithDuplicateRetry(function () use ($request) {
                return DB::transaction(fn () => $this->service->store($request, $this->title));
            });
            $changed = collect($codes)->first(fn ($code) => $code->wasChanged);

            return response()->json([
                'success' => true,
                'message' => $this->title . ' ' . __('general.data_was_save_successfully'),
                'redirect' => route($this->view . 'index'),
                'meta' => [
                    'code_changed' => (bool) $changed,
                    'requested_code' => $changed?->requestedCode,
                    'resolved_code' => $changed?->resolvedCode,
                ],
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'success' => false,
                'message' => 'Line : ' . $th->getLine() . '<br>' . $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $data = $this->service->getById($id);

        return response()->json($data);
    }

    public function showOrder(string $id)
    {
        $data = $this->service->getById($id);
        
        $hasMismatch = false;
        if ($data) {
            $hasMismatch = $this->service->checkRoutePriceMismatch($data);
        }

        $customerDetailOrder = $this->service->getCustomerDetailOrder($data->code);
        $route = Route::where('code', $data->routeCode)->first();
        $component = CostComponent::get();
        $cost = OrderCost::where('orderCode', $data->code)->get();
        $totalPrice = 0;
        $allowance = 0;

        // if (isset($data->route->routeDetail)) {
        //     $dataRoute = $data->route->routeDetail;

        //     foreach ($dataRoute as $item) {
        //         if ($item->costComponent->type == 'Allowance') {
        //             if ($item->amount != 0) {
        //                 $allowance = $item->amount;
        //             }

        //             if ($item->percentage) {
        //                 $route = Route::where('code', $item->routeCode)->first();

        //                 $allowance = $route->price * ($item->percentage / 100);
        //             }
        //         }
        //     }
        //     $totalPrice = $allowance;
        // }

        $bonus = TonaseBonus::where('min', '<=', $data->qty)->where('max', '>=', $data->qty)->first();

        if ($bonus) {
            $totalPrice += $bonus->value;
        }

        $addCost = 0;
        if (isset($data->cost)) {
            foreach ($data->cost as $item) {
                $addCost += $item->nominal;
            }
        }

        $totalPrice += $addCost;

        return view($this->view . 'show')
            ->with('view', $this->view)
            ->with('data', $data)
            ->with('route', $route)
            ->with('component', $component)
            ->with('orderCost', OrderCostType::cases())
            ->with('cost', $cost)
            ->with('customerDetailOrder', $customerDetailOrder)
            ->with('hasMismatch', $hasMismatch)
            ->with('title', $this->title);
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

        $hasMismatch = $this->service->checkRoutePriceMismatch($data);

        // Check if status is 5 or 6 - cannot edit for non-authorized roles
        if (! in_array(Auth::user()->roleCode, ['SPRADMIN', 'SPRUSER']) && in_array($data->status, [5, 6])) {
            return redirect()->route($this->view . 'index')->with('fail', 'Cannot edit order with status 5 or 6');
        }

        $material = $this->materialSvc->findAll();
        $customer = $this->customerSvc->findAll();
        $orderType = $this->orderTypeSvc->findAll();
        $routeType = $this->routeTypeSvc->findAll();
        $fleetType = $this->fleetTypeSvc->findAll();
        $driver = $this->driverSvc->findDriver();
        $company = $this->companySvc->findAll();

        // Load routes untuk customer ini, dan pastikan route yang sedang di-edit juga included
        $routes = Route::where('customerCode', $data->customerCode)->with(['originLocation', 'destinationLocation'])->get();

        // Jika route order tidak ada di list (misalnya customer berubah), tambahkan route tersebut
        if ($data->routeCode && ! $routes->where('code', $data->routeCode)->first()) {
            $currentRoute = Route::where('code', $data->routeCode)->with(['originLocation', 'destinationLocation'])->first();
            if ($currentRoute) {
                $routes->push($currentRoute);
            }
        }

        $route = $routes;

        $cost = OrderCost::where('orderCode', $data->code)->get();
        $fleet = $this->service->getFleet($data->fleetCode);
        if ($data->fleetCode && ! $fleet->where('code', $data->fleetCode)->first()) {
            $currentFleet = Fleet::withTrashed()->with('company')->where('code', $data->fleetCode)->first();
            if ($currentFleet) {
                $fleet->push($currentFleet);
            }
        }
        $component = CostComponent::get();
        $customerDetailOrder = $this->service->getCustomerDetailOrder($data->code);
        $unit = $this->unitSvc->findAll();

        $data->loadMissing(['invoiceDetail.invoice.payments', 'invoiceDetail.invoice.claims']);

        return view($this->view . 'edit')
            ->with('view', $this->view)
            ->with('title', $this->title)
            ->with('material', $material)
            ->with('customer', $customer)
            ->with('orderType', $orderType)
            ->with('routeType', $routeType)
            ->with('fleetType', $fleetType)
            ->with('driver', $driver)
            // ->with('origin', $origin)
            // ->with('destination', $destination)
            ->with('route', $route)
            ->with('cost', $cost)
            ->with('orderCost', OrderCostType::cases())
            ->with('component', $component)
            ->with('fleet', $fleet)
            ->with('company', $company)
            ->with('customerDetailOrder', $customerDetailOrder)
            ->with('unit', $unit)
            ->with('hasMismatch', $hasMismatch)
            ->with('pphOnChargeLocked', $data->isPphOnChargeLocked())
            ->with('linkedInvoice', $data->invoiceDetail?->invoice)
            ->with('data', $data);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $data = $this->service->getById($id);

        // Check if status is 5 or 6 - cannot edit for non-authorized roles
        if (! in_array(Auth::user()->roleCode, ['SPRADMIN', 'SPRUSER']) && in_array($data->status, [5, 6])) {
            return redirect()->route($this->view . 'index')->with('fail', 'Cannot update order with status 5 or 6');
        }

        $validator = Validator::make($request->all(), [
            'shipmentNumber' => ['required', 'string', 'max:255'],
            'routeData' => 'required|exists:route,code',
        ]);

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }

        try {
            $code = app(UniqueCodeService::class)->runWithDuplicateRetry(function () use ($request, $id) {
                return DB::transaction(fn () => $this->service->update($request, $id, $this->title));
            });

            $redirect = redirect()->route($this->view . 'index')
                ->with('success', $this->title . ' ' . __('general.data_was_update_succesfully'));

            return $code->wasChanged ? $redirect->with('code_replaced', $code->flashPayload()) : $redirect;
        } catch (\Throwable $th) {
            return redirect()->back()->with('error', 'Line : ' . $th->getLine() . '<br>' . $th->getMessage())->withInput();
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        $data = $this->service->getById($id);

        // Check if status is 5 or 6 - cannot delete
        if (in_array($data->status, [5, 6])) {
            return redirect()->route($this->view . 'index')->with('fail', 'Cannot delete order with status 5 or 6');
        }

        // Jaga integritas dokumen finansial: order yang sudah dipakai nota vendor
        // atau faktur pelanggan tidak boleh dihapus — dokumen tsb akan kehilangan data order.
        if ($data->vendorPayments()->exists() || $data->invoiceDetail()->exists()) {
            return redirect()->route($this->view . 'index')->with('fail', 'Order tidak dapat dihapus karena sudah memiliki nota vendor atau faktur. Hapus/batalkan dokumen terkait terlebih dahulu.');
        }

        try {
            $this->service->destroy($id, $this->title);
        } catch (\DomainException $exception) {
            return redirect()->route($this->view . 'index')->with('fail', $exception->getMessage());
        }

        return redirect()->route($this->view . 'index')->with('success', 'Delete Data Success');
    }

    private function filteredOrderQuery(Request $request)
    {
        $data = $this->service->datatable();

        // Filter untuk role non-SPRADMIN/SPRUSER hanya tampilkan status 0, 1, 2
        $isAuthorized = in_array(Auth::user()->roleCode, ['SPRADMIN', 'SPRUSER']);

        // Pengecualian: User dengan nama/username mengandung "putri" atau "devi" hanya bisa melihat status 0, 1, 2
        $userName = strtolower(Auth::user()->name ?? '');
        $userUsername = strtolower(Auth::user()->username ?? '');
        if (str_contains($userName, 'putri') || str_contains($userName, 'devi') ||
            str_contains($userUsername, 'putri') || str_contains($userUsername, 'devi')) {
            $isAuthorized = false;
        }

        if (! $isAuthorized) {
            $data->whereIn('status', [0, 1, 2]);
        }

        if ($request->filled('plateNumber')) {
            $data = $data->wherePlateNumberLike($request->plateNumber);
        }

        if ($request->filled('driverName')) {
            $data = $data->whereDriverNameLike($request->driverName);
        }

        // Definisikan kolom filter dengan alias
        $filters = [
            'customer_name' => $request->customerName,
            'fleetType_name' => $request->fleetTypeName,
            'shipmentNumber' => $request->shipmentNumber,
            // 'origin' => $request->origin,
            'destination' => $request->destination,
            'orderTypeCode' => $request->orderTypeCode,
        ];

        // Hubungkan alias ke relasi dan kolom yang sesuai
        $relations = [
            'customer_name' => 'customer.name',
            'fleetType_name' => 'fleet.type.name',
            // 'origin' => 'route.originLocation.name',
            'destination' => 'route.destinationLocation.name',
        ];

        $dateFilters = [
            'orderDate' => [
                'start' => $request->startDate,
                'end' => $request->endDate,
            ],
        ];

        return FilterHelper::applyFilters($data, $filters, $relations, $dateFilters);
    }

    public function datatable(Request $request)
    {
        if ($request->ajax()) {
            $data = $this->filteredOrderQuery($request);

            return Datatables::of($data)
                ->addIndexColumn()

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

                ->editColumn('route.name', function ($row) {
                    $routeName = '';

                    if (isset($row->route->name)) {
                        $routeName = $row->route->name;
                    }

                    return $routeName;
                })
                ->editColumn('route.originLocation.name', function ($row) {
                    $origin = '';

                    if (isset($row->route->originLocation->name)) {
                        $origin = $row->route->originLocation->name;
                    }

                    return $origin;
                })
                ->editColumn('customer.name', function ($row) {
                    $customer = '';

                    if (isset($row->customer->name)) {
                        $customer = $row->customer->name;
                    }

                    return $customer;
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

                ->editColumn('fleet.type.name', function ($row) {
                    $fleetType = '';

                    if (isset($row->fleet->type->name)) {
                        $fleetType = $row->fleet->type->name;
                    }

                    return $fleetType;
                })

                ->editColumn('material.name', function ($row) {
                    $material = '';

                    if (isset($row->material->name)) {
                        $material = $row->material->name;
                    }

                    return $material;
                })

                ->editColumn('status', function ($row) {
                    $status = '';

                    if (isset($row->orderStatus->name)) {
                        $status = Auth::user()->languange == 'id' ? $row->orderStatus->nama : $row->orderStatus->name;
                    }

                    return $status;
                })

                ->editColumn('route.destinationLocation.name', function ($row) {
                    $destination = '';

                    if (isset($row->route->destinationLocation->name)) {
                        $destination = $row->route->destinationLocation->name;
                    }

                    return $destination;
                })
                ->addColumn('tonase', function ($row) {
                    if (isset($row->route->routeTypeCode)) {
                        if ($row->route->routeTypeCode == 'TONASE') {
                            return '' . number_format($row->route->price, 2, ',', '.');
                        }
                    }

                    return '' . 0;
                })

                ->addColumn('bonus', function ($row) {
                    $bonus = TonaseBonus::where('min', '<=', $row->qty)->where('max', '>=', $row->qty)->first();

                    if ($bonus) {
                        $this->totalPrice += $bonus->value;

                        return '' . number_format($bonus->value, 0, ',', '.');
                    }

                    return '' . 0;
                })
                ->addColumn('cost', function ($row) {
                    $cost = 0;
                    if (isset($row->cost)) {
                        foreach ($row->cost as $item) {
                            $cost += $item->nominal;
                        }
                    }
                    $this->totalPrice += $cost;

                    return '' . number_format($cost, 0, ',', '.');
                })

                ->addColumn('orderType', function ($row) {
                    // Determine order type from fleet's company.type
                    $type = '';

                    if (isset($row->fleet->company->type)) {
                        $isExternal = strtolower($row->fleet->company->type) === 'external';
                        $type = $isExternal ? 'External' : 'Internal';
                    }

                    return $type;
                })
                ->addColumn('totalPrice', function () {
                    return '' . number_format($this->totalPrice, 0, ',', '.');
                })
                ->addColumn('price', function ($row) {
                    return 'Rp ' . number_format($row->routeAmount ?? 0, 2, ',', '.');
                })
                ->addColumn('harga_vendor', function ($row) {
                    return 'Rp ' . number_format($row->vendorPrice ?? 0, 2, ',', '.');
                })
                ->addColumn('harga_vendor_pribadi', function ($row) {
                    return 'Rp ' . number_format($row->personalVendorPrice ?? 0, 2, ',', '.');
                })
                ->addColumn('action', function ($row) {

                    $note = '';
                    $finishOrder = '';
                    $delete = '';
                    $edit = '';
                    $addDriver = '';
                    $costComponent = '';
                    $isAuthorized = in_array(Auth::user()->roleCode, ['SPRADMIN', 'SPRUSER']);
                    $canEdit = $row->status < 4;

                    // Tombol Add Driver - muncul di semua status order
                    $addDriver = '<a href="javascript:addOrderDriver(\'' . $row->id . '\', \'' . $row->code . '\')"
                                class="btn btn-icon btn-sm bg-warning-subtle me-1"
                                data-bs-toggle="tooltip" title="Add Driver">
                                    <i class="mdi mdi-account-plus fs-14 text-warning"></i>
                                </a>';

                    // Tombol Cost Component - muncul untuk role authorized (SPRADMIN/SPRUSER)
                    if ($isAuthorized) {
                        $costComponent = '<a href="javascript:manageCostComponent(\'' . $row->id . '\', \'' . $row->code . '\')"
                                    class="btn btn-icon btn-sm bg-secondary-subtle me-1"
                                    data-bs-toggle="tooltip" title="Kelola Komponen Biaya">
                                        <i class="mdi mdi-cash fs-14 text-secondary"></i>
                                    </a>';
                    }

                    // Edit button - untuk role SPRADMIN/SPRUSER atau status < 5
                    if ($isAuthorized || $canEdit) {

                        $edit = '<a href="' . route($this->view . 'edit', $row->id) . '"
                        class="btn btn-icon btn-sm bg-primary-subtle me-1"
                        data-bs-toggle="tooltip" title="Edit">
                            <i class="mdi mdi-pencil-outline fs-14 text-primary"></i>
                        </a>';
                    }

                    if ($row->notes) {
                        $note = '<a href="javascript:showModal(\'' . $row->id . '\')"
                                class="btn btn-icon btn-sm bg-info-subtle me-1"
                                data-bs-toggle="tooltip" title="Note">
                                    <i class="mdi mdi-text-box fs-14 text-info"></i>
                                </a>';
                    }

                    // Delete dan finish order - untuk role authorized (SPRADMIN/SPRUSER) atau status < 5 untuk delete
                    $finishOrder = '<a href="javascript:finishOrder(\'' . $row->id . '\')"
                            class="btn btn-icon btn-sm bg-success-subtle me-1"
                            data-bs-toggle="tooltip" title="Finish Order">
                                <i class="mdi mdi-check-bold fs-14 text-success"></i>
                            </a>';

                    // Delete - untuk role authorized atau status < 5
                    if ($isAuthorized || $canEdit) {
                        $delete = ' <a href="javascript:deleteData(\'' . $row->id . '\')"
                        class="btn btn-icon btn-sm bg-danger-subtle me-1"
                        data-bs-toggle="tooltip" title="Delete">
                            <i class="mdi mdi-delete fs-14 text-danger"></i>
                        </a>';
                    }

                    $btn = '<td>
                      <a href="' . route($this->view . 'show-order', $row->id) . '"
                        class="btn btn-icon btn-sm bg-success-subtle me-1"
                        data-bs-toggle="tooltip" title="Show">
                            <i class="mdi mdi-eye fs-14 text-success"></i>
                        </a>
                        ' . $edit . '
                        ' . $delete . '
                        ' . $note . '
                        ' . $finishOrder . '
                        ' . $addDriver . '
                        ' . $costComponent . '
                    </td>';

                    return $btn;
                })
                ->editColumn('orderDate', function ($row) {
                    return Carbon::parse($row->orderDate)->format('d-m-Y');
                })
                ->rawColumns(['action', 'status', 'fleet.type.name', 'fleet.plateNumber', 'customer.name', 'route.destinationLocation.name', 'material.name', 'driver.name', 'cost', 'bonus', 'tonase', 'totalPrice', 'price', 'harga_vendor', 'harga_vendor_pribadi'])
                ->toJson();
        }
    }

    public function finishOrder(string $id)
    {
        $data = $this->service->getById($id);

        if (! $data) {
            return redirect()->route($this->view . 'index')->with('fail', 'Data not found');
        }

        $this->service->finishOrder($id);

        return redirect()->route($this->view . 'index')->with('success', __('menu_order.finish_order_was_successfull'));
    }

    public function storeOrderDriver(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'orderCode' => 'required',
            'driverCode' => 'required',
            'description' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return redirect()->route($this->view . 'index')
                ->withErrors($validator)
                ->withInput()
                ->with('fail', 'Validation failed');
        }

        try {
            DB::beginTransaction();

            // Fetch order and check permission/status
            $order = \App\Models\Operational\Order::where('code', $request->orderCode)->first();

            if (! $order) {
                DB::rollBack();
                if ($request->ajax()) {
                    return response()->json(['success' => false, 'message' => 'Order not found']);
                }

                return redirect()->route($this->view . 'index')->with('fail', 'Order not found');
            }

            // Only SPRADMIN/SPRUSER can change the driver when status >= 4
            if (! in_array(auth()->user()->roleCode, ['SPRADMIN', 'SPRUSER']) && $order->status >= 4) {
                DB::rollBack();
                $message = 'Tidak diizinkan mengganti supir untuk status order ini';

                if ($request->ajax()) {
                    return response()->json(['success' => false, 'message' => $message]);
                }

                return redirect()->route($this->view . 'index')->with('fail', $message);
            }

            $driverName = Employee::where('code', $request->driverCode)->value('name');

            $orderDriver = new \App\Models\Operational\OrderDriver;
            $orderDriver->code = GenerateCode::generateCode('ODR');
            $orderDriver->orderCode = $request->orderCode;
            $orderDriver->driverCode = $request->driverCode;
            $orderDriver->driverName = $driverName;
            $orderDriver->description = $request->description;
            $orderDriver->save();

            // Update active driver on order beserta snapshot namanya
            $order->driverCode = $request->driverCode;
            $order->driverName = $driverName;
            $order->save();

            DB::commit();

            if ($request->ajax()) {
                return response()->json(['success' => true, 'message' => __('menu_order.change_driver_success')]);
            }

            return redirect()->route($this->view . 'index')->with('success', __('menu_order.change_driver_success'));
        } catch (\Exception $e) {
            DB::rollback();

            if ($request->ajax()) {
                return response()->json(['success' => false, 'message' => __('menu_order.change_driver_failed') . ': ' . $e->getMessage()]);
            }

            return redirect()->route($this->view . 'index')->with('fail', __('menu_order.change_driver_failed') . ': ' . $e->getMessage());
        }
    }

    public function getOrderDrivers(Request $request)
    {
        $orderCode = $request->input('orderCode');

        if (! $orderCode) {
            return response()->json(['success' => false, 'message' => 'Order code is required']);
        }

        try {
            $orderDrivers = \App\Models\Operational\OrderDriver::with('driver')
                ->where('orderCode', $orderCode)
                ->orderBy('created_at', 'desc')
                ->get();

            return response()->json([
                'success' => true,
                'data' => $orderDrivers,
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    public function deleteOrderDriver(Request $request)
    {
        $id = $request->input('id');

        if (! $id) {
            return response()->json(['success' => false, 'message' => 'ID is required']);
        }

        try {
            DB::beginTransaction();

            $orderDriver = \App\Models\Operational\OrderDriver::find($id);

            if (! $orderDriver) {
                return response()->json(['success' => false, 'message' => 'Data not found']);
            }

            $orderDriver->delete();

            DB::commit();

            return response()->json(['success' => true, 'message' => 'Supir berhasil dihapus']);
        } catch (\Exception $e) {
            DB::rollback();

            return response()->json(['success' => false, 'message' => 'Gagal menghapus supier: ' . $e->getMessage()]);
        }
    }

    public function excelOrder(Request $request)
    {
        return Excel::download(new OrderReport($request), 'Order-Report.xlsx');
    }

    public function pdfOrder(Request $request)
    {
        $orders = $this->filteredOrderQuery($request)->get();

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

        $mpdf->WriteHTML(view('operational.order.report.order-pdf', [
            'orders' => $orders,
            'title' => $this->title,
            'filterSummary' => $this->buildPdfFilterSummary($request),
            'printedAt' => now(),
        ])->render());

        return response($mpdf->Output('', 'S'))
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'inline; filename="Order-Report-'.now()->format('YmdHis').'.pdf"');
    }

    private function buildPdfFilterSummary(Request $request): array
    {
        $summary = [];

        if ($request->filled('startDate') || $request->filled('endDate')) {
            $start = $request->filled('startDate') ? Carbon::parse($request->startDate)->format('d-m-Y') : 'Awal';
            $end = $request->filled('endDate') ? Carbon::parse($request->endDate)->format('d-m-Y') : 'Sekarang';
            $summary[] = 'Periode Order: '.$start.' s/d '.$end;
        }
        if ($request->filled('plateNumber')) {
            $summary[] = 'No. Polisi: '.$request->plateNumber;
        }
        if ($request->filled('driverName')) {
            $summary[] = 'Supir: '.$request->driverName;
        }
        if ($request->filled('customerName')) {
            $summary[] = 'Customer: '.$request->customerName;
        }
        if ($request->filled('fleetTypeName')) {
            $summary[] = 'Tipe Armada: '.$request->fleetTypeName;
        }
        if ($request->filled('shipmentNumber')) {
            $summary[] = 'Shipment No: '.$request->shipmentNumber;
        }
        if ($request->filled('orderTypeCode')) {
            $summary[] = 'Tipe Order: '.$request->orderTypeCode;
        }
        if ($request->filled('destination')) {
            $summary[] = 'Tujuan: '.$request->destination;
        }

        return $summary;
    }

    public function deleteCost($id)
    {
        $cost = OrderCost::where('id', $id)->with(['order'])->first();

        if (! $cost) {
            return redirect()->back()->with('error', 'Cost not found');
        }

        $orderId = $cost->order->id;
        $cost->delete();

        return redirect()->route($this->view . 'edit', $orderId)->with('success', 'Delete Data Success');
    }

    public function getOrderCosts(Request $request)
    {
        $orderCode = $request->input('orderCode');

        if (! $orderCode) {
            return response()->json(['success' => false, 'message' => 'Order code is required']);
        }

        try {
            $orderCosts = OrderCost::with('costComponent')
                ->where('orderCode', $orderCode)
                ->where('type', 'On Charge')
                ->get();

            return response()->json([
                'success' => true,
                'data' => $orderCosts,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error loading order costs: ' . $e->getMessage(),
            ]);
        }
    }

    public function storeOrderCost(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'orderCode' => 'required',
            'nominal' => 'required|min:0',
        ]);

        if ($validator->fails()) {
            if ($request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => $validator->errors()->first(),
                ]);
            }

            return redirect()->back()
                ->withErrors($validator)
                ->withInput()
                ->with('fail', 'Validation failed');
        }

        try {
            DB::beginTransaction();

            $orderCost = new OrderCost;
            $orderCost->code = GenerateCode::generateCode('OCT');
            $orderCost->orderCode = $request->orderCode;
            $orderCost->driverCode = $request->driverCode ?? null;
            $orderCost->componentType = $request->componentType; // Simpan component code dari select
            $orderCost->nominal = (int) str_replace('.', '', $request->nominal);
            $orderCost->type = 'On Charge';
            $orderCost->description = $request->description ?? null;
            $orderCost->is_route = 0; // Custom/tambahan user, bukan dari route
            $orderCost->save();

            // Auto upsert salary & commission cost components
            OrderDriverSalaryService::syncForOrder($request->orderCode);
            OrderCommissionService::syncForOrder($request->orderCode);

            // Biaya On Charge ikut menentukan tagihan → sinkronkan nominal nota.
            $this->syncOrderNotaAmounts($request->orderCode);

            DB::commit();

            if ($request->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Komponen biaya berhasil ditambahkan',
                ]);
            }

            return redirect()->back()->with('success', 'Komponen biaya berhasil ditambahkan');
        } catch (\Exception $e) {
            DB::rollback();

            if ($request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Gagal menambahkan komponen biaya: ' . $e->getMessage(),
                ]);
            }

            return redirect()->back()->with('fail', 'Gagal menambahkan komponen biaya: ' . $e->getMessage());
        }
    }

    public function deleteOrderCost(Request $request)
    {
        try {
            $cost = OrderCost::find($request->id);

            if (! $cost) {
                return response()->json([
                    'success' => false,
                    'message' => 'Komponen biaya tidak ditemukan',
                ]);
            }

            $orderCode = $cost->orderCode;
            $cost->delete();

            // Auto sync salary & commission cost components
            OrderDriverSalaryService::syncForOrder($orderCode);
            OrderCommissionService::syncForOrder($orderCode);

            // Biaya On Charge ikut menentukan tagihan → sinkronkan nominal nota.
            $this->syncOrderNotaAmounts($orderCode);

            return response()->json([
                'success' => true,
                'message' => 'Komponen biaya berhasil dihapus',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal menghapus komponen biaya: ' . $e->getMessage(),
            ]);
        }
    }

    public function routeOrder($customerId, $routeTypeCode)
    {
        $customer = Customer::where('id', $customerId)->first();
        $route = Route::where('customerCode', $customer->code)
            ->where('routeTypeCode', $routeTypeCode)
            ->with(['routeDetail', 'originLocation', 'destinationLocation', 'material'])
            ->get();

        return $route;
    }

    public function originCustomer($customerCode, $routeTypeCode)
    {
        $originLocationArr = Route::where('customerCode', $customerCode)
            ->where('routeTypeCode', $routeTypeCode)
            ->pluck('originLocationCode');

        return Location::whereIn('code', $originLocationArr)->get();
    }

    public function destinationCustomer($customerCode, $routeTypeCode, $originLocationCode)
    {
        $destinationLocationArr = Route::where('customerCode', $customerCode)
            ->where('routeTypeCode', $routeTypeCode)
            ->where('originLocationCode', $originLocationCode)
            ->pluck('destinationLocationCode');

        return Location::whereIn('code', $destinationLocationArr)->get();
    }

    public function routeOrderDetail($routeCode)
    {
        $route = Route::where('code', $routeCode)
            ->with('routeDetail', 'routeDetail.costComponent')
            ->first();

        return $route->routeDetail;
    }

    public function generateCode(Request $request)
    {
        $date = $request->date;

        $code = GenerateCode::generateCodeAscDate(
            'ORD',
            Order::class,
            'orderDate',
            $date,
        );

        return response()->json(['code' => $code]);
    }

    public function shipmentFormat($id)
    {
        $data = $this->service->shipmentFormat($id);

        return $data;
    }

    public function deleteOrderMaterial($id)
    {
        $this->service->deleteOrderMaterial($id);

        return redirect()->back()->with('success', __('general.delete_data_success'));
    }

    private function normalizeFleetType($type): ?string
    {
        if (is_object($type) && isset($type->value)) {
            $type = $type->value;
        }

        if (! is_string($type)) {
            return null;
        }

        $normalized = strtolower(trim($type));

        if (! in_array($normalized, ['internal', 'external'], true)) {
            return null;
        }

        return $normalized;
    }

    private function resolveFleetType(?Fleet $fleet): string
    {
        if (! $fleet) {
            return '';
        }

        $fleetType = $this->normalizeFleetType($fleet->company?->type);

        // Internal fleets may not be linked to fleet_company, treat missing type as internal.
        return $fleetType ?? 'internal';
    }

    public function calculateOrderPrice(Request $request)
    {
        try {
            $customerCode = $request->customerCode;
            $fleetCode = $request->fleetCode;
            $routeCode = $request->routeCode;
            $orderDate = $request->orderDate;
            $qty = (float) ($request->qty ?? 1);

            // Initialize response data
            $response = [
                'success' => true,
                'price' => 0,
                'routeAmount' => 0,
                'vendorPrice' => 0,
                'vendorPriceSingle' => 0,
                'personalVendorPrice' => 0,
                'personalVendorPriceSingle' => 0,
                'isExternal' => false,
                'isSameCompany' => false,
                'fleetType' => '',
            ];

            // Get customer data
            $customer = null;
            if ($customerCode) {
                $customer = Customer::with('company')->where('code', $customerCode)->first();
            }

            // Get fleet data
            $fleet = null;
            if ($fleetCode) {
                $fleet = Fleet::with('company.company')->where('code', $fleetCode)->first();

                $fleetType = $this->resolveFleetType($fleet);
                if ($fleetType !== '') {
                    $response['fleetType'] = $fleetType;
                    $response['isExternal'] = $fleetType === 'external';
                }
            }

            // Check if Customer's company matches FleetCompany's company (hanya berlaku mulai 1 Oktober 2026)
            $isSameCompany = false;
            $isEffectiveNewRule = empty($orderDate) || $orderDate >= '2026-10-01';
            if ($isEffectiveNewRule && $fleet && $fleet->company && $fleet->company->company && $customer && $customer->company) {
                $fleetCompanyCode = $fleet->company->company->code ?? null;
                $customerCompanyCode = $customer->company->code ?? null;
                $isSameCompany = ($fleetCompanyCode && $customerCompanyCode && $fleetCompanyCode === $customerCompanyCode);
            }
            $response['isSameCompany'] = $isSameCompany;

            // Get route data
            if ($routeCode) {
                $route = Route::where('code', $routeCode)->first();

                if ($route) {
                    // Order bisa menunjuk rute milik customer lain (label rute
                    // identik). Bila ada rute setara milik customer ini, harga
                    // master mengikuti rute customer tersebut.
                    if ($customerCode && $route->customerCode && $route->customerCode !== $customerCode) {
                        $response['routeCustomerMismatch'] = true;
                        $response['routeCustomerCode'] = $route->customerCode;

                        $resolvedRoute = $route->resolveForCustomer($customerCode);
                        if ($resolvedRoute) {
                            $response['resolvedRouteCode'] = $resolvedRoute->code;
                            $route = $resolvedRoute;
                        }
                    }

                    $unitPrice = (float) ($route->price ?? 0);
                    $routeAmount = $unitPrice * $qty;

                    // Price calculations (always show these)
                    $response['price'] = $unitPrice; // harga satuan
                    $response['routeAmount'] = $routeAmount; // total

                    if ($isSameCompany) {
                        // Aturan baru: ketika perusahaan customer sama dengan perusahaan armada internal
                        $vendorPriceSingle = ($qty > 0) ? ($routeAmount / $qty) : $unitPrice;

                        $response['vendorPriceSingle'] = $vendorPriceSingle;
                        $response['vendorPrice'] = $routeAmount;
                        $response['personalVendorPriceSingle'] = 0;
                        $response['personalVendorPrice'] = 0;
                    } elseif ($response['isExternal']) {
                        // External: only vendor price is used
                        $routePriceExt = null;
                        if (isset($fleet) && $fleet->company) {
                            $routePriceExt = \App\Models\Data\RoutePriceExternal::where('route_id', $route->id)
                                ->where('fleet_company_id', $fleet->company->id)
                                ->first();
                        }

                        $vendorPriceSingle = (float) ($routePriceExt ? $routePriceExt->amount : 0);

                        $response['vendorPriceSingle'] = $vendorPriceSingle;
                        $response['vendorPrice'] = $vendorPriceSingle * $qty;
                        $response['personalVendorPriceSingle'] = 0;
                        $response['personalVendorPrice'] = 0;

                        if ($vendorPriceSingle == 0) {
                            $response['priceNotSet'] = true;
                        }
                    } else {
                        // Internal (berbeda perusahaan atau tanpa relasi): only personal vendor price is used
                        $personalVendorPriceSingle = (float) ($route->personalVendorPrice ?? 0);

                        $response['personalVendorPriceSingle'] = $personalVendorPriceSingle;
                        $response['personalVendorPrice'] = $personalVendorPriceSingle * $qty;
                        $response['vendorPriceSingle'] = 0;
                        $response['vendorPrice'] = 0;

                        if ($personalVendorPriceSingle == 0) {
                            $response['priceNotSetInternal'] = true;
                        }
                    }
                }
            }

            return response()->json($response);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Sinkronkan nominal nota (vendor & Pembayaran Langsung) dengan harga order
     * terkini. Kegagalan sinkronisasi hanya menjadi peringatan, bukan error.
     */
    private function syncOrderNotaAmounts(string $orderCode): void
    {
        app(\App\Services\Finance\VendorPaymentService::class)->syncNotaForOrderSafely($orderCode);
        app(\App\Services\Finance\DirectPaymentService::class)->syncNotaForOrderSafely($orderCode);
    }

    /**
     * Recalculate vendorPrice and personalVendorPrice based on unit price (satuan) x qty in the order table.
     * Only accessible by System Administrator.
     */
    public function recalculateVendorPrices(Request $request)
    {
        if (auth()->user()->roleCode !== 'SPRADMIN' && auth()->user()->role?->name !== 'System Administrator') {
            return response()->json([
                'success' => false,
                'message' => 'Hanya System Administrator yang diizinkan untuk melakukan tindakan ini.'
            ], 403);
        }

        try {
            DB::beginTransaction();

            $orders = Order::select('id', 'code', 'qty', 'vendorPriceSingle', 'personalVendorPriceSingle', 'vendorPrice', 'personalVendorPrice')->get();
            $updatedCount = 0;
            $updatedOrderCodes = [];

            foreach ($orders as $order) {
                $qty = (float) ($order->qty ?? 0);
                $vendorPriceSingle = (float) ($order->vendorPriceSingle ?? 0);
                $personalVendorPriceSingle = (float) ($order->personalVendorPriceSingle ?? 0);

                $vendorPrice = round($vendorPriceSingle * $qty, 2);
                $personalVendorPrice = round($personalVendorPriceSingle * $qty, 2);

                if (abs((float) $order->vendorPrice - $vendorPrice) > 0.001 ||
                    abs((float) $order->personalVendorPrice - $personalVendorPrice) > 0.001) {
                    Order::where('id', $order->id)->update([
                        'vendorPrice' => $vendorPrice,
                        'personalVendorPrice' => $personalVendorPrice,
                    ]);
                    $updatedCount++;
                    $updatedOrderCodes[] = $order->code;
                }
            }

            DB::commit();

            // Nominal nota vendor yang memuat order tersebut ikut disinkronkan.
            $notaSynced = 0;
            $vendorPaymentSvc = app(\App\Services\Finance\VendorPaymentService::class);
            $notaNumbers = \App\Models\Finance\VendorPayment::whereIn('orderCode', $updatedOrderCodes)
                ->whereNotNull('nota_number')
                ->pluck('nota_number')
                ->unique();

            foreach ($notaNumbers as $notaNumber) {
                try {
                    if ($vendorPaymentSvc->syncNotaFromOrders($notaNumber)['changed']) {
                        $notaSynced++;
                    }
                } catch (\Throwable $th) {
                    report($th);
                }
            }

            return response()->json([
                'success' => true,
                'message' => "Berhasil menghitung ulang harga vendor. Total {$updatedCount} order diperbarui dari " . $orders->count() . " order."
                    . ($notaSynced > 0 ? " {$notaSynced} nota vendor ikut disinkronkan." : ''),
            ]);
        } catch (\Throwable $th) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan: ' . $th->getMessage(),
            ], 500);
        }
    }
}
