<?php

namespace App\Http\Controllers;

use App\Helpers\ExcelExporter;
use App\Helpers\PermissionHelper;
use App\Models\BonOut;
use App\Models\BonOutItem;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\ItemUOM;
use App\Models\Stock;
use App\Models\StockTransaction;
use App\Models\WorkOrder;
use App\Models\AuditLog;
use App\Models\WorkOrderItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;

class BonOutController extends Controller
{
    private const STATUSES = [
        'on_progress' => 'On Progress',
        'completed'   => 'Completed',
        'cancelled'   => 'Cancelled',
    ];

    public function index(Request $request)
    {
        if (!PermissionHelper::canView('bon_outs')) {
            return PermissionHelper::denyAccess('bon_outs', 'view');
        }

        $month  = $request->input('month');
        $year   = $request->input('year', date('Y'));
        $status = $request->input('status');

        $query = BonOut::with(['creator', 'workOrder.customer'])
            ->orderBy('issued_date', 'desc')
            ->orderBy('id', 'desc');

        if ($month) {
            $query->whereMonth('issued_date', (int) $month);
        }
        if ($year) {
            $query->whereYear('issued_date', (int) $year);
        }
        if ($status) {
            $query->where('status', $status);
        }

        $bonOuts = $query->get();

        $allYears  = BonOut::selectRaw('YEAR(issued_date) as year')
            ->distinct()->orderBy('year', 'desc')->pluck('year');
        $statuses = self::STATUSES;

        return view('bon_outs.index', compact('bonOuts', 'month', 'year', 'status', 'allYears', 'statuses'));
    }

    public function exportExcel(Request $request)
    {
        if (!PermissionHelper::canView('bon_outs')) {
            return PermissionHelper::denyAccess('bon_outs', 'view');
        }

        $month  = $request->input('month');
        $year   = $request->input('year', date('Y'));
        $status = $request->input('status');

        $query = BonOut::with(['creator', 'workOrder.customer'])
            ->orderBy('issued_date', 'desc')
            ->orderBy('id', 'desc');

        if ($month) {
            $query->whereMonth('issued_date', (int) $month);
        }
        if ($year) {
            $query->whereYear('issued_date', (int) $year);
        }
        if ($status) {
            $query->where('status', $status);
        }

        $bonOuts = $query->get();

        $typeLabels = [1 => 'Workshop', 2 => 'Regular', 3 => 'Adjustment'];

        $rows = [];
        foreach ($bonOuts as $bonOut) {
            $rows[] = [
                $bonOut->bon_out_number,
                $typeLabels[$bonOut->bon_out_type] ?? '-',
                $bonOut->issued_date->format('Y-m-d'),
                $bonOut->workOrder->wo_number ?? '-',
                $bonOut->workOrder->customer->name ?? '-',
                $bonOut->workOrder->vehicle_plate ?? '-',
                self::STATUSES[$bonOut->status] ?? ucwords(str_replace('_', ' ', $bonOut->status)),
                $bonOut->creator->name ?? '-',
            ];
        }

        return ExcelExporter::download(
            'Bon Out',
            ['Bon Out #', 'Type', 'Date', 'Work Order', 'Customer', 'Vehicle', 'Status', 'Created By'],
            $rows,
            ['A' => 20, 'B' => 12, 'C' => 12, 'D' => 16, 'E' => 28, 'F' => 12, 'G' => 14, 'H' => 18],
            'Bon-Out-' . now()->format('Ymd') . '.xlsx'
        );
    }

    /**
     * Parse an uploaded Excel file into sectioned material rows for the
     * WO-linked create form. Creates nothing — returns JSON the create
     * page uses to pre-fill the section cards for review.
     */
    public function parseImport(Request $request)
    {
        if (!PermissionHelper::canCreate('bon_outs')) {
            return response()->json(['message' => 'You do not have permission to create Bon Outs.'], 403);
        }

        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv|max:5120',
        ]);

        try {
            $spreadsheet = IOFactory::load($request->file('file')->getRealPath());
        } catch (\Exception $e) {
            report($e);
            return response()->json(['message' => 'Could not read the Excel file. Please make sure it is a valid .xlsx, .xls or .csv file.'], 422);
        }

        // Prefer an "Entry" sheet, fall back to the active sheet
        $sheet = null;
        foreach ($spreadsheet->getSheetNames() as $name) {
            if (stripos($name, 'entry') !== false) {
                $sheet = $spreadsheet->getSheetByName($name);
                break;
            }
        }
        $sheet = $sheet ?? $spreadsheet->getActiveSheet();

        $rows = $sheet->toArray(null, true, false, false);

        // Locate the header row by finding an "Item Code"-like column
        $headerRow = null;
        $colMap    = [];
        foreach ($rows as $idx => $row) {
            $map = [];
            foreach ($row as $ci => $cell) {
                // Strip UTF-8 BOM so a BOM-prefixed first cell still matches
                $key = strtolower(str_replace([' ', '_', '-'], '', trim(str_replace("\xEF\xBB\xBF", '', (string) $cell))));
                if ($key === '') {
                    continue;
                }
                if (in_array($key, ['section', 'sect', 'bagian'])) {
                    $map['section'] = $ci;
                }
                if (in_array($key, ['itemcode', 'code', 'sku', 'kode', 'kodeitem', 'kodebarang'])) {
                    $map['item_code'] = $ci;
                }
                if (in_array($key, ['qty', 'quantity', 'qtyused', 'actualqty', 'jumlah'])) {
                    $map['qty'] = $ci;
                }
                if (in_array($key, ['price', 'unitprice', 'sellingprice', 'harga', 'hargajual'])) {
                    $map['price'] = $ci;
                }
                if (in_array($key, ['remark', 'remarks', 'note', 'notes', 'keterangan'])) {
                    $map['remark'] = $ci;
                }
            }
            if (isset($map['item_code'])) {
                $headerRow = $idx;
                $colMap    = $map;
                break;
            }
        }

        if ($headerRow === null) {
            return response()->json(['message' => "Could not find a header row with an 'Item Code' column."], 422);
        }

        // Section cell → section letter (accepts the letter or the section name)
        $sectionAliases = [
            'A' => 'A', 'DEMPUL' => 'A',
            'B' => 'B', 'CAT'    => 'B',
            'C' => 'C', 'VERNIS' => 'C',
            'D' => 'D', 'POLES'  => 'D', 'POLESDANKEBERSIHANAKHIR' => 'D', 'KEBERSIHAN' => 'D',
            'E' => 'E', 'SPAREPART' => 'E', 'SPAREPARTS' => 'E',
        ];

        $parseNumber = static function ($value, float $default = 0.0): float {
            if ($value === null) {
                return $default;
            }
            // Real numeric cells are already correct — string heuristics would turn 1.234 into 1234
            if (is_int($value) || is_float($value)) {
                return (float) $value;
            }
            $raw = str_replace(' ', '', trim((string) $value));
            if ($raw === '') {
                return $default;
            }
            if (str_contains($raw, ',')) {
                // Indonesian format: dot = thousand separator, comma = decimal
                $raw = str_replace('.', '', $raw);
                $raw = str_replace(',', '.', $raw);
            } elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $raw)) {
                // Dot-grouped thousands like 150.000 or 1.500.000
                $raw = str_replace('.', '', $raw);
            }
            return is_numeric($raw) ? (float) $raw : $default;
        };

        // Preload active items once — avoids a query per row and makes
        // code matching case-insensitive
        $itemsByCode = Item::with(['smallestUom', 'stocks'])
            ->where('is_active', true)
            ->get()
            ->keyBy(fn ($i) => strtoupper($i->code));

        $items    = [];
        $warnings = [];
        $errors   = [];
        $rowNum   = $headerRow + 1;

        foreach (array_slice($rows, $headerRow + 1) as $row) {
            $rowNum++;

            $sectCell = isset($colMap['section']) ? trim(str_replace("\xEF\xBB\xBF", '', (string) ($row[$colMap['section']] ?? ''))) : '';
            $code     = trim(str_replace("\xEF\xBB\xBF", '', (string) ($row[$colMap['item_code']] ?? '')));
            $qtyRaw   = isset($colMap['qty'])    ? ($row[$colMap['qty']] ?? null)    : null;
            $priceRaw = isset($colMap['price'])  ? ($row[$colMap['price']] ?? null)  : null;
            $remark   = isset($colMap['remark']) ? trim((string) ($row[$colMap['remark']] ?? '')) : '';

            // Skip fully blank rows
            if ($code === '' && $sectCell === '' && trim((string) $qtyRaw) === '' && $remark === '') {
                continue;
            }

            if ($code === '') {
                $errors[] = "Row $rowNum: Item Code is blank.";
                continue;
            }

            $section = $sectionAliases[strtoupper(str_replace([' ', '_', '-', '.'], '', $sectCell))] ?? null;
            if (!$section) {
                $errors[] = "Row $rowNum ($code): invalid Section '$sectCell' — use A–E or a section name (DEMPUL, CAT, VERNIS, POLES, SPAREPART).";
                continue;
            }

            $item = $itemsByCode->get(strtoupper($code));
            if (!$item) {
                $errors[] = "Row $rowNum: item code '$code' not found (or inactive).";
                continue;
            }
            if ($section === 'E' && $item->item_type !== 'SP') {
                $errors[] = "Row $rowNum ($code): only sparepart (SP) items can go into Section E.";
                continue;
            }

            $qty   = $parseNumber($qtyRaw, 0);
            $price = $parseNumber($priceRaw, -1);

            if ($qty <= 0) {
                $warnings[] = "Row $rowNum ($code): Qty missing — please fill it in before saving.";
                $qty = null;
            }

            $priceOut = ($section === 'E' && $price > 0) ? $price : null;
            if ($section === 'E' && $priceOut === null) {
                $warnings[] = "Row $rowNum ($code): Section E (Sparepart) — please enter a Selling Price, spareparts are billed to the customer.";
            }

            if ($qty !== null) {
                $available = $item->stocks->sum('quantity');
                if ($qty > $available) {
                    $warnings[] = "Row $rowNum ($code): qty $qty exceeds available stock ($available).";
                }
            }

            $items[] = [
                'section' => $section,
                'item_id' => $item->id,
                'code'    => $item->code,
                'qty'     => $qty,
                'price'   => $priceOut,
                'remark'  => $remark,
            ];
        }

        if (empty($items) && empty($errors) && empty($warnings)) {
            return response()->json(['message' => 'No data rows found below the header.'], 422);
        }

        return response()->json(compact('items', 'warnings', 'errors'));
    }

    /**
     * Download the Excel template used by the Bon Out import.
     */
    public function importTemplate()
    {
        if (!PermissionHelper::canCreate('bon_outs')) {
            return PermissionHelper::denyAccess('bon_outs', 'create');
        }

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Entry');

        $sheet->fromArray(['Section', 'Item Code', 'Qty', 'Price', 'Remark'], null, 'A1');
        $sheet->getStyle('A1:E1')->applyFromArray([
            'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1F497D']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
        ]);
        $sheet->getStyle('A1')->applyFromArray([
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '375623']],
        ]);

        $sheet->fromArray([
            ['A', 'B0001',  200,  '',      'Day 1 - dempul'],
            ['B', 'A0005',  0.5,  '',      ''],
            ['C', 'A0010',  300,  '',      ''],
            ['D', 'C0003',  1,    '',      'poles akhir'],
            ['E', 'SP0001', 1,    250000,  'Front bumper'],
        ], null, 'A2');

        foreach ([10, 14, 10, 14, 30] as $i => $w) {
            $sheet->getColumnDimension(chr(65 + $i))->setWidth($w);
        }
        $sheet->freezePane('A2');

        $note = $spreadsheet->createSheet();
        $note->setTitle('Notes');
        $lines = [
            'Bon Out Import — Section Codes',
            '',
            'A = DEMPUL',
            'B = CAT',
            'C = VERNIS',
            'D = POLES dan KEBERSIHAN AKHIR',
            'E = SPAREPART',
            '',
            'Rules',
            '- Item Code must match an existing item code in the system.',
            '- Qty is in the item\'s smallest UOM (e.g. GR, ML, PCS) and must be > 0.',
            '- Section E: only sparepart (SP) items allowed, and Price is required (> 0)',
            '  because spareparts are billed to the customer.',
            '- Price is only used for Section E. It is ignored for sections A–D (internal use, not billed).',
            '- Rows with a blank Item Code are skipped.',
            '- Rows that fail validation are reported and skipped — the rest still import.',
        ];
        foreach ($lines as $i => $line) {
            $note->setCellValue('A' . ($i + 1), $line);
        }
        $note->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $note->getStyle('A3:A7')->getFont()->setBold(true);
        $note->getStyle('A9')->getFont()->setBold(true);
        $note->getColumnDimension('A')->setWidth(70);

        $spreadsheet->setActiveSheetIndex(0);

        $writer   = new Xlsx($spreadsheet);
        $filename = 'Bon-Out-Import-Template.xlsx';

        return response()->streamDownload(function () use ($writer) {
            $writer->save('php://output');
        }, $filename, [
            'Content-Type'  => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    /**
     * Show the form to create a Bon Out for an in-progress Work Order.
     * Pre-fills items from WO items but allows adding new materials.
     * Multiple Bon Outs can be created for the same Work Order (multi-day work).
     */
    public function createFromWO(WorkOrder $workOrder)
    {
        if (!PermissionHelper::canCreate('bon_outs')) {
            return PermissionHelper::denyAccess('bon_outs', 'create');
        }

        // Allow creating Bon Out only for in-progress Work Orders
        if ($workOrder->status !== 'in_progress') {
            return redirect()->route('work_orders.show', $workOrder)
                ->with('error', 'Bon Out can only be created for in-progress Work Orders. Please start the Work Order first.');
        }

        // Load WO data with stock information
        $workOrder->load(['items.item.smallestUom', 'items.item.itemUoms.uom', 'items.item.stocks', 'customer']);

        // Get all items for adding new materials
        $allItems = Item::with(['smallestUom', 'stocks'])->where('is_active', true)->orderBy('name')->get();

        return view('bon_outs.create', compact('workOrder', 'allItems'));
    }

    /**
     * Show the form to create a standalone Bon Out (Stock Adjustment Out / Type 3).
     * No Work Order required — user picks items and quantities.
     */
    public function createStandalone()
    {
        if (!PermissionHelper::canCreate('bon_outs')) {
            return PermissionHelper::denyAccess('bon_outs', 'create');
        }

        $items = Item::with(['smallestUom', 'stocks'])
            ->orderBy('name')
            ->get();

        return view('bon_outs.create_standalone', compact('items'));
    }

    public function store(Request $request)
    {
        if (!PermissionHelper::canCreate('bon_outs')) {
            return PermissionHelper::denyAccess('bon_outs', 'create');
        }

        $isStandalone = !$request->filled('work_order_id');

        if ($isStandalone) {
            return $this->storeStandalone($request);
        }

        return $this->storeFromWO($request);
    }

    /**
     * Store a Bon Out linked to a Work Order (Type 1 or 2).
     * Allows adding new materials not in the original WO.
     * Only saves items with actual_quantity > 0.
     */
    private function storeFromWO(Request $request)
    {
        $validated = $request->validate([
            'work_order_id'              => 'required|exists:work_orders,id',
            'bon_out_type'               => 'required|in:1,3',
            'notes'                      => 'nullable|string',
            'items'                      => 'required|array|min:1',
            'items.*.item_id'            => 'required|exists:items,id',
            'items.*.actual_quantity'    => 'required|numeric|min:0',
            'items.*.work_order_item_id' => 'nullable|exists:work_order_items,id',
            'items.*.unit_price'         => 'nullable|numeric|min:0',
            'items.*.bon_out_section'    => 'nullable|in:A,B,C,D,E',
            'items.*.remark'             => 'nullable|string|max:255',
        ]);

        // Section E only accepts sparepart (SP) items
        $eItemIds = collect($validated['items'])
            ->filter(fn($i) => ($i['bon_out_section'] ?? null) === 'E')
            ->pluck('item_id');
        if ($eItemIds->isNotEmpty()) {
            $nonSparepart = Item::whereIn('id', $eItemIds)->where('item_type', '!=', 'SP')->first();
            if ($nonSparepart) {
                return back()->withInput()->with('error', "Item {$nonSparepart->code} is not a sparepart — only sparepart (SP) items are allowed in Section E.");
            }
        }

        // Sparepart section (E) items must be billed — require a selling price
        foreach ($validated['items'] as $itemData) {
            if (($itemData['bon_out_section'] ?? null) === 'E' && (float) ($itemData['actual_quantity'] ?? 0) > 0) {
                if (empty($itemData['unit_price']) || (float) $itemData['unit_price'] <= 0) {
                    return back()->withInput()->with('error', 'Sparepart (Section E) items must have a Selling Price greater than 0, since they are billed to the customer.');
                }
            }
        }

        $workOrder = WorkOrder::with('items.item')->findOrFail($validated['work_order_id']);

        if ($workOrder->status !== 'in_progress') {
            return back()->with('error', 'Work Order must be in progress to create a Bon Out.');
        }

        // Filter out items with zero quantity - only save items actually used
        $itemsToSave = array_filter($validated['items'], function ($item) {
            return $item['actual_quantity'] > 0;
        });

        if (empty($itemsToSave)) {
            return back()->with('error', 'Please enter at least one item with quantity greater than zero.');
        }

        // Check stock availability for all items
        $stockErrors = [];
        foreach ($itemsToSave as $itemData) {
            $item = Item::with('stocks')->findOrFail($itemData['item_id']);
            $availableStock = $item->stocks->sum('quantity');
            $requestedQty = $itemData['actual_quantity'];

            if ($requestedQty > $availableStock) {
                $stockErrors[] = "{$item->name}: Requested {$requestedQty}, but only {$availableStock} available in stock.";
            }
        }

        if (!empty($stockErrors)) {
            return back()->withInput()->with('error', 'Insufficient stock:<br>' . implode('<br>', $stockErrors));
        }

        // Auto-generate bon out number (category-based like Bon In)
        // Type 1 = Workshop materials, Type 2 = Regular purchase, Type 3 = Stock adjustment
        $bonOutType = (int) $validated['bon_out_type'];
        $lastBonOut = BonOut::where('bon_out_type', $bonOutType)->orderBy('id', 'desc')->first();
        $base = $bonOutType * 100000;
        $lastSeq = $lastBonOut ? (int) $lastBonOut->bon_out_number - $base : 0;
        $nextSeq = $lastSeq + 1;
        $bonOutNumber = (string) ($base + $nextSeq);

        DB::beginTransaction();
        try {
            $bonOut = BonOut::create([
                'work_order_id'  => $workOrder->id,
                'bon_out_number' => $bonOutNumber,
                'bon_out_type'   => $bonOutType,
                'issued_date'    => now()->toDateString(),
                'issued_to'      => $workOrder->customer->name ?? null,
                'purpose'        => "Bon Out for WO {$workOrder->wo_number}",
                'notes'          => $validated['notes'] ?? null,
                'status'         => 'on_progress',
                'created_by'     => Auth::id(),
            ]);

            foreach ($itemsToSave as $itemData) {
                $item = Item::with('smallestUom')->findOrFail($itemData['item_id']);

                // Get demand_quantity from WO item if it exists, otherwise 0 (for new materials)
                $demandQuantity = 0;
                if (!empty($itemData['work_order_item_id'])) {
                    $woItem = $workOrder->items()->find($itemData['work_order_item_id']);
                    $demandQuantity = $woItem ? $woItem->demand_quantity : 0;
                }

                // Only Section E (sparepart) is billed, so only it keeps a selling price
                $unitPrice = (($itemData['bon_out_section'] ?? null) === 'E'
                    && isset($itemData['unit_price']) && (float) $itemData['unit_price'] > 0)
                    ? (float) $itemData['unit_price']
                    : null;

                BonOutItem::create([
                    'bon_out_id'          => $bonOut->id,
                    'work_order_item_id'  => $itemData['work_order_item_id'] ?? null,
                    'item_id'             => $item->id,
                    'uom_id'              => $item->smallestUom?->id,
                    'demand_quantity'     => $demandQuantity,
                    'actual_quantity'     => $itemData['actual_quantity'],
                    'unit_price'          => $unitPrice,
                    'remark'              => $itemData['remark'] ?? null,
                    'bon_out_section'     => $itemData['bon_out_section'] ?? null,
                ]);

                // Update WO item actual_quantity if it's from the WO
                if (!empty($itemData['work_order_item_id'])) {
                    $woItem = WorkOrderItem::find($itemData['work_order_item_id']);
                    if ($woItem) {
                        // Accumulate actual quantity (for multi-day bon outs)
                        $currentActual = $woItem->actual_quantity ?? 0;
                        $woItem->update(['actual_quantity' => $currentActual + $itemData['actual_quantity']]);
                    }
                }
            }

            DB::commit();

            return redirect()->route('bon_outs.show', $bonOut)
                ->with('success', 'Bon Out created successfully. Review and complete to deduct stock.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->withInput()->with('error', 'Failed to create Bon Out: ' . $e->getMessage());
        }
    }

    /**
     * Store a standalone Bon Out (Type 3 — Stock Adjustment Out).
     * No Work Order required; user selects items and quantities to write off.
     */
    private function storeStandalone(Request $request)
    {
        $validated = $request->validate([
            'bon_out_type'         => 'required|in:2,3',
            'purpose'              => 'required|string|max:255',
            'notes'                => 'nullable|string',
            'items'                => 'required|array|min:1',
            'items.*.item_id'      => 'required|exists:items,id',
            'items.*.quantity'     => 'required|numeric|min:0.01',
        ]);

        // Auto-generate bon out number based on type (200001+ for type 2, 300001+ for type 3)
        $bonOutType = (int) $validated['bon_out_type'];
        $lastBonOut = BonOut::where('bon_out_type', $bonOutType)->orderBy('id', 'desc')->first();
        $base = $bonOutType * 100000;
        $lastSeq = $lastBonOut ? (int) $lastBonOut->bon_out_number - $base : 0;
        $nextSeq = $lastSeq + 1;
        $bonOutNumber = (string) ($base + $nextSeq);

        DB::beginTransaction();
        try {
            $bonOut = BonOut::create([
                'work_order_id'  => null,
                'bon_out_number' => $bonOutNumber,
                'bon_out_type'   => $bonOutType,
                'issued_date'    => now()->toDateString(),
                'issued_to'      => Auth::user()?->name,
                'purpose'        => $validated['purpose'],
                'notes'          => $validated['notes'] ?? null,
                'status'         => 'on_progress',
                'created_by'     => Auth::id(),
            ]);

            foreach ($validated['items'] as $itemData) {
                $item = Item::with('smallestUom')->findOrFail($itemData['item_id']);

                BonOutItem::create([
                    'bon_out_id'      => $bonOut->id,
                    'item_id'         => $item->id,
                    'uom_id'          => $item->smallestUom?->id,
                    'demand_quantity' => $itemData['quantity'],
                    'actual_quantity' => $itemData['quantity'],
                ]);
            }

            DB::commit();

            $typeLabel = $bonOutType === 2 ? 'Regular Purchase Bon Out' : 'Adjustment Bon Out';
            return redirect()->route('bon_outs.show', $bonOut)
                ->with('success', "{$typeLabel} created. Review and complete to deduct stock.");
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->withInput()->with('error', 'Failed to create Bon Out: ' . $e->getMessage());
        }
    }

    public function show(BonOut $bonOut)
    {
        if (!PermissionHelper::canView('bon_outs')) {
            return PermissionHelper::denyAccess('bon_outs', 'view');
        }

        $bonOut->load([
            'creator',
            'completer',
            'canceller',
            'workOrder.customer',
            'workOrder.activeInvoice',
            'items.item.smallestUom',
            'items.item.itemUoms.uom',
        ]);

        return view('bon_outs.show', compact('bonOut'));
    }

    public function edit(BonOut $bonOut)
    {
        if (!PermissionHelper::canUpdate('bon_outs')) {
            return PermissionHelper::denyAccess('bon_outs', 'update');
        }

        if ($bonOut->status !== 'on_progress') {
            return redirect()->route('bon_outs.show', $bonOut)
                ->with('error', 'Only on-progress Bon Outs can be edited.');
        }

        $bonOut->load([
            'workOrder.customer',
            'items.item.smallestUom',
            'items.item.stocks',
        ]);

        $allItems = Item::with(['smallestUom', 'stocks'])
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        return view('bon_outs.edit', compact('bonOut', 'allItems'));
    }

    public function update(Request $request, BonOut $bonOut)
    {
        if (!PermissionHelper::canUpdate('bon_outs')) {
            return PermissionHelper::denyAccess('bon_outs', 'update');
        }

        if ($bonOut->status !== 'on_progress') {
            return redirect()->route('bon_outs.show', $bonOut)
                ->with('error', 'Only on-progress Bon Outs can be edited.');
        }

        $validated = $request->validate([
            'notes'                      => 'nullable|string',
            'items'                      => 'required|array|min:1',
            'items.*.bon_out_item_id'    => 'nullable|exists:bon_out_items,id',
            'items.*.item_id'            => 'required|exists:items,id',
            'items.*.actual_quantity'    => 'required|numeric|min:0',
            'items.*.work_order_item_id' => 'nullable|exists:work_order_items,id',
            'items.*.unit_price'         => 'nullable|numeric|min:0',
            'items.*.bon_out_section'    => 'nullable|in:A,B,C,D,E',
            'items.*.remark'             => 'nullable|string|max:255',
        ]);

        // Section E only accepts sparepart (SP) items
        $eItemIds = collect($validated['items'])
            ->filter(fn($i) => ($i['bon_out_section'] ?? null) === 'E')
            ->pluck('item_id');
        if ($eItemIds->isNotEmpty()) {
            $nonSparepart = Item::whereIn('id', $eItemIds)->where('item_type', '!=', 'SP')->first();
            if ($nonSparepart) {
                return back()->withInput()->with('error', "Item {$nonSparepart->code} is not a sparepart — only sparepart (SP) items are allowed in Section E.");
            }
        }

        // Sparepart section (E) items must be billed — require a selling price
        foreach ($validated['items'] as $itemData) {
            if (($itemData['bon_out_section'] ?? null) === 'E' && (float) ($itemData['actual_quantity'] ?? 0) > 0) {
                if (empty($itemData['unit_price']) || (float) $itemData['unit_price'] <= 0) {
                    return back()->withInput()->with('error', 'Sparepart (Section E) items must have a Selling Price greater than 0, since they are billed to the customer.');
                }
            }
        }

        // Filter out zero-quantity rows for new items (existing rows can be 0 = not used today)
        $itemsToProcess = array_filter($validated['items'], function ($item) {
            return (float) $item['actual_quantity'] >= 0;
        });

        if (empty($itemsToProcess)) {
            return back()->with('error', 'Please enter at least one item.');
        }

        DB::beginTransaction();
        try {
            $bonOut->update(['notes' => $validated['notes'] ?? null]);

            // Handle existing items — update their actual_quantity
            $existingIds = [];
            foreach ($itemsToProcess as $itemData) {
                if (!empty($itemData['bon_out_item_id'])) {
                    $bonOutItem = BonOutItem::findOrFail($itemData['bon_out_item_id']);

                    // Keep the linked WO line's actual_quantity in sync with the delta
                    if ($bonOutItem->work_order_item_id) {
                        $delta  = (float) $itemData['actual_quantity'] - (float) $bonOutItem->actual_quantity;
                        $woItem = WorkOrderItem::find($bonOutItem->work_order_item_id);
                        if ($woItem && $delta != 0) {
                            $woItem->update([
                                'actual_quantity' => max(0, (float) $woItem->actual_quantity + $delta),
                            ]);
                        }
                    }

                    $newSection = $itemData['bon_out_section'] ?? $bonOutItem->bon_out_section;
                    $newPrice   = $newSection === 'E'
                        ? ($itemData['unit_price'] ?? $bonOutItem->unit_price)
                        : null;

                    $bonOutItem->update([
                        'actual_quantity' => $itemData['actual_quantity'],
                        'unit_price'      => $newPrice,
                        'bon_out_section' => $newSection,
                        'remark'          => $itemData['remark'] ?? $bonOutItem->remark,
                    ]);
                    $existingIds[] = $bonOutItem->id;
                }
            }

            // Handle new items (no bon_out_item_id)
            foreach ($itemsToProcess as $itemData) {
                if (empty($itemData['bon_out_item_id']) && (float) $itemData['actual_quantity'] > 0) {
                    $item = Item::with('smallestUom')->findOrFail($itemData['item_id']);

                    $demandQty = 0;
                    $woItem = null;
                    if (!empty($itemData['work_order_item_id'])) {
                        $woItem = WorkOrderItem::find($itemData['work_order_item_id']);
                        $demandQty = $woItem ? $woItem->demand_quantity : 0;
                    }

                    $unitPrice = (($itemData['bon_out_section'] ?? null) === 'E'
                        && isset($itemData['unit_price']) && (float) $itemData['unit_price'] > 0)
                        ? (float) $itemData['unit_price']
                        : null;

                    BonOutItem::create([
                        'bon_out_id'         => $bonOut->id,
                        'work_order_item_id' => $itemData['work_order_item_id'] ?? null,
                        'item_id'            => $item->id,
                        'uom_id'             => $item->smallestUom?->id,
                        'demand_quantity'    => $demandQty,
                        'actual_quantity'    => $itemData['actual_quantity'],
                        'unit_price'         => $unitPrice,
                        'bon_out_section'    => $itemData['bon_out_section'] ?? null,
                        'remark'             => $itemData['remark'] ?? null,
                    ]);

                    // New WO-linked lines also consume demand — accumulate like storeFromWO
                    if ($woItem) {
                        $woItem->update([
                            'actual_quantity' => (float) $woItem->actual_quantity + (float) $itemData['actual_quantity'],
                        ]);
                    }
                }
            }

            DB::commit();

            return redirect()->route('bon_outs.show', $bonOut)
                ->with('success', 'Bon Out updated successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->withInput()->with('error', 'Failed to update Bon Out: ' . $e->getMessage());
        }
    }

    /**
     * Complete the Bon Out:
     *  - Deduct actual quantities from stock
     *  - No leftover returns (stock wasn't reserved upfront)
     *  - No invoice generation (invoice created when WO is completed)
     */
    public function complete(BonOut $bonOut)
    {
        if (!PermissionHelper::canUpdate('bon_outs')) {
            return PermissionHelper::denyAccess('bon_outs', 'update');
        }

        if ($bonOut->status !== 'on_progress') {
            return back()->with('error', 'Only on-progress Bon Out can be completed.');
        }

        $bonOut->load(['items.item.smallestUom', 'workOrder']);

        $isStandalone = $bonOut->bon_out_type == 3;

        DB::beginTransaction();
        try {
            $cogmMaterial = 0.0;

            foreach ($bonOut->items as $bonOutItem) {
                $item      = $bonOutItem->item;
                $actualQty = (float) $bonOutItem->actual_quantity;

                // Get or create stock record
                $stock = Stock::firstOrCreate(
                    ['item_id' => $item->id, 'location' => 'default'],
                    ['quantity' => 0, 'avg_cost' => 0]
                );

                // Capture avg_cost before any change for COGM calculation
                $avgCostAtIssue = (float) $stock->avg_cost;

                // Store unit cost on the bon out item for COGS tracking
                $bonOutItem->update(['unit_cost' => $avgCostAtIssue]);

                if ($actualQty > 0) {
                    // Deduct actual consumed quantity from stock
                    $stock->quantity = max(0, $stock->quantity - $actualQty);
                    $stock->save();

                    $refNotes = $isStandalone
                        ? "Stock adjustment out via Bon Out #{$bonOut->bon_out_number}"
                        : "Issued via Bon Out #{$bonOut->bon_out_number} for WO #{$bonOut->workOrder?->wo_number}";

                    StockTransaction::create([
                        'item_id'          => $item->id,
                        'transaction_type' => 'out',
                        'quantity'         => -$actualQty,
                        'unit_cost'        => $avgCostAtIssue,
                        'balance_after'    => $stock->quantity,
                        'avg_cost_after'   => (float) $stock->avg_cost,
                        'location'         => 'default',
                        'reference_type'   => $isStandalone ? 'ADJUSTMENT_OUT' : 'BON_OUT',
                        'reference_id'     => $bonOut->id,
                        'notes'            => $refNotes,
                        'created_by'       => Auth::id(),
                    ]);

                    // Accumulate material cost for COGM
                    $cogmMaterial += $actualQty * $avgCostAtIssue;
                }
            }

            // Push items with selling price into WO billing — Section E (sparepart) only
            if (!$isStandalone && $bonOut->work_order_id) {
                $woNeedsRecalc = false;
                foreach ($bonOut->items as $bonOutItem) {
                    if (
                        $bonOutItem->bon_out_section !== 'E'
                        || (float) $bonOutItem->actual_quantity <= 0
                        || (float) $bonOutItem->unit_price <= 0
                    ) {
                        continue;
                    }

                    if ($bonOutItem->work_order_item_id) {
                        // Selling price came from a Bon Out for an original WO demand line
                        $woItem = WorkOrderItem::find($bonOutItem->work_order_item_id);
                        if ($woItem) {
                            $newTotal = (float) $bonOutItem->actual_quantity * (float) $bonOutItem->unit_price;
                            $existingTotal = (float) ($woItem->total_price ?? 0);
                            $woItem->update([
                                'unit_price'  => $bonOutItem->unit_price,
                                'total_price' => $existingTotal + $newTotal,
                            ]);
                            $woNeedsRecalc = true;
                        }
                    } else {
                        // Extra material not originally on WO — create a new billed line
                        WorkOrderItem::create([
                            'work_order_id'   => $bonOut->work_order_id,
                            'bon_out_item_id' => $bonOutItem->id,
                            'item_id'         => $bonOutItem->item_id,
                            'uom_id'          => $bonOutItem->uom_id,
                            'demand_quantity' => $bonOutItem->actual_quantity,
                            'actual_quantity' => $bonOutItem->actual_quantity,
                            'unit_price'      => $bonOutItem->unit_price,
                            'total_price'     => (float) $bonOutItem->actual_quantity * (float) $bonOutItem->unit_price,
                        ]);
                        $woNeedsRecalc = true;
                    }
                }
                if ($woNeedsRecalc) {
                    $bonOut->workOrder->calculateTotals();
                }
            }

            $bonOut->update([
                'status'       => 'completed',
                'total_cogs'   => $cogmMaterial,
                'completed_by' => Auth::id(),
                'completed_at' => now(),
            ]);

            DB::commit();

            $msg = $isStandalone
                ? 'Adjustment Bon Out completed. Stock has been deducted.'
                : 'Bon Out completed successfully. Stock has been deducted.';

            return redirect()->route('bon_outs.show', $bonOut)
                ->with('success', $msg);
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Failed to complete Bon Out: ' . $e->getMessage());
        }
    }

    public function print(BonOut $bonOut)
    {
        if (!PermissionHelper::canView('bon_outs')) {
            return PermissionHelper::denyAccess('bon_outs', 'view');
        }

        $bonOut->load(['workOrder.customer', 'items.item.smallestUom', 'items.workOrderItem', 'creator']);
        return view('bon_outs.print', compact('bonOut'));
    }

    /**
     * Cancel a Bon Out:
     *  - On-progress: release the WO demand quantities accumulated at creation
     *  - Completed: additionally return issued quantities to stock and revert
     *    any billed material lines pushed into the Work Order
     */
    public function cancel(BonOut $bonOut)
    {
        if (!PermissionHelper::canUpdate('bon_outs')) {
            return PermissionHelper::denyAccess('bon_outs', 'update');
        }

        if (!in_array($bonOut->status, ['on_progress', 'completed'])) {
            return back()->with('error', 'This Bon Out is already cancelled.');
        }

        $wasCompleted = $bonOut->status === 'completed';

        $bonOut->load(['items', 'workOrder']);

        // Billed material lines are locked in once the WO has a live invoice
        if (
            $wasCompleted && $bonOut->workOrder
            && $bonOut->workOrder->invoice()->where('status', '!=', 'cancelled')->exists()
        ) {
            return back()->with('error', 'Cannot cancel this Bon Out: the linked Work Order already has an Invoice. Cancel the invoice first.');
        }

        DB::beginTransaction();
        try {
            if ($wasCompleted) {
                // Return issued quantities to stock at the same cost they left with
                foreach ($bonOut->items as $bonOutItem) {
                    $qty = (float) $bonOutItem->actual_quantity;
                    if ($qty <= 0) {
                        continue;
                    }

                    $stock = Stock::firstOrCreate(
                        ['item_id' => $bonOutItem->item_id, 'location' => 'default'],
                        ['quantity' => 0, 'avg_cost' => 0]
                    );

                    $unitCost = (float) ($bonOutItem->unit_cost ?? 0);
                    $stock->addQuantity($qty, $unitCost > 0 ? $unitCost : null);

                    StockTransaction::create([
                        'item_id'          => $bonOutItem->item_id,
                        'transaction_type' => 'in',
                        'quantity'         => $qty,
                        'unit_cost'        => $unitCost > 0 ? $unitCost : null,
                        'balance_after'    => $stock->quantity,
                        'avg_cost_after'   => (float) $stock->avg_cost,
                        'location'         => 'default',
                        'reference_type'   => 'BON_OUT_CANCEL',
                        'reference_id'     => $bonOut->id,
                        'notes'            => "Returned via cancellation of Bon Out #{$bonOut->bon_out_number}",
                        'created_by'       => Auth::id(),
                    ]);
                }

                // Reverse billed material amounts pushed into WO billing at completion
                if ($bonOut->bon_out_type != 3 && $bonOut->work_order_id) {
                    $woNeedsRecalc = false;
                    foreach ($bonOut->items as $bonOutItem) {
                        $qty   = (float) $bonOutItem->actual_quantity;
                        $price = (float) ($bonOutItem->unit_price ?? 0);
                        if ($qty <= 0 || $price <= 0) {
                            continue;
                        }

                        // Only Section E lines are billed — but still reverse rows that
                        // were billed before this rule and keep a link to this item.
                        if (
                            $bonOutItem->bon_out_section !== 'E'
                            && !$bonOutItem->work_order_item_id
                            && !WorkOrderItem::where('bon_out_item_id', $bonOutItem->id)->exists()
                        ) {
                            continue;
                        }

                        if ($bonOutItem->work_order_item_id) {
                            // Original WO demand line — subtract this Bon Out's contribution
                            $woItem = WorkOrderItem::find($bonOutItem->work_order_item_id);
                            if ($woItem) {
                                $remaining = (float) ($woItem->total_price ?? 0) - ($qty * $price);
                                $woItem->update($remaining > 0
                                    ? ['total_price' => $remaining]
                                    : ['unit_price' => null, 'total_price' => null]);
                                $woNeedsRecalc = true;
                            }
                        } else {
                            // Extra billed line created by this Bon Out — remove it
                            $extraLine = WorkOrderItem::where('bon_out_item_id', $bonOutItem->id)->first()
                                ?? WorkOrderItem::where('work_order_id', $bonOut->work_order_id)
                                ->whereNull('bon_out_item_id')
                                ->where('item_id', $bonOutItem->item_id)
                                ->where('actual_quantity', $bonOutItem->actual_quantity)
                                ->where('unit_price', $bonOutItem->unit_price)
                                ->orderByDesc('id')
                                ->first();
                            if ($extraLine) {
                                $extraLine->delete();
                                $woNeedsRecalc = true;
                            }
                        }
                    }
                    if ($woNeedsRecalc) {
                        $bonOut->workOrder->calculateTotals();
                    }
                }
            }

            // WO demand lines accumulate actual_quantity at creation — release it
            $this->releaseWorkOrderUsage($bonOut);

            $bonOut->update([
                'status'       => 'cancelled',
                'cancelled_by' => Auth::id(),
                'cancelled_at' => now(),
            ]);

            DB::commit();

            $msg = $wasCompleted
                ? 'Bon Out cancelled. Issued quantities have been returned to stock.'
                : 'Bon Out cancelled.';

            return redirect()->route('bon_outs.show', $bonOut)->with('success', $msg);
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Failed to cancel Bon Out: ' . $e->getMessage());
        }
    }

    /**
     * Subtract this Bon Out's quantities from the linked WO demand lines.
     * Creation accumulates actual_quantity on work_order_items, so cancelling
     * or deleting must give it back.
     */
    private function releaseWorkOrderUsage(BonOut $bonOut): void
    {
        if (!$bonOut->work_order_id) {
            return;
        }

        $bonOut->loadMissing('items');
        foreach ($bonOut->items as $bonOutItem) {
            if (!$bonOutItem->work_order_item_id) {
                continue;
            }

            $woItem = WorkOrderItem::find($bonOutItem->work_order_item_id);
            if ($woItem) {
                $woItem->update([
                    'actual_quantity' => max(0, (float) $woItem->actual_quantity - (float) $bonOutItem->actual_quantity),
                ]);
            }
        }
    }

    public function destroy(BonOut $bonOut)
    {
        if (!PermissionHelper::canDelete('bon_outs')) {
            return PermissionHelper::denyAccess('bon_outs', 'delete');
        }

        if ($bonOut->status === 'completed') {
            return back()->with('error', 'Cannot delete a completed Bon Out.');
        }

        DB::beginTransaction();
        try {
            // On-progress Bon Outs still hold WO demand quantities — release them.
            // Cancelled Bon Outs were already released by cancel().
            if ($bonOut->status === 'on_progress') {
                $this->releaseWorkOrderUsage($bonOut);
            }

            $bonOut->delete();

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Failed to delete Bon Out: ' . $e->getMessage());
        }

        return redirect()->route('bon_outs.index')
            ->with('success', 'Bon Out deleted.');
    }
}
