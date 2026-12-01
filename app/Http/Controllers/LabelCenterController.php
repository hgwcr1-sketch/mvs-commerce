<?php

namespace App\Http\Controllers;

use App\Models\BranchLabelSetting;
use App\Models\Brand;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\PurchaseVerification;
use App\Services\Labels\Code128Barcode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class LabelCenterController extends Controller
{
    public const TEMPLATES = [
        'name_price' => 'Nombre + precio',
        'name_price_barcode' => 'Nombre + precio + código de barras',
        'barcode_large' => 'Código de barras grande',
        'price_large' => 'Precio grande',
        'sku' => 'Código / SKU',
        'custom_simple' => 'Plantilla configurable simple',
    ];

    public const SIZES = ['32x19' => '32 × 19 mm', '40x25' => '40 × 25 mm', BranchLabelSetting::DEFAULT_SIZE => '42 × 30 mm', '50x30' => '50 × 30 mm', '60x40' => '60 × 40 mm'];

    public const PRINT_MODES = ['a4', 'thermal'];

    private function requireBranch(): RedirectResponse|int
    {
        $branchId = session('active_branch_id');
        if (! $branchId) {
            return redirect()->route('labels.index')->with('warning', 'Seleccione una sucursal para configurar e imprimir etiquetas.');
        }
        return (int) $branchId;
    }

    public function index(Request $request)
    {
        $companyId = (int) session('active_company_id');
        $branchId = $this->requireBranch();
        if ($branchId instanceof RedirectResponse) {
            return view('labels.select-branch');
        }
        $likeOperator = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
        $query = Product::query()->where('company_id', $companyId)->with(['category:id,name', 'brand:id,name', 'barcodes' => fn ($query) => $query->where('is_active', true)]);

        if ($search = trim((string) $request->query('search'))) {
            $query->where(fn ($q) => $q->where('name', $likeOperator, "%{$search}%")
                ->orWhere('internal_code', $likeOperator, "%{$search}%")
                ->orWhere('barcode', $likeOperator, "%{$search}%")
                ->orWhereHas('barcodes', fn ($barcode) => $barcode->where('is_active', true)->where('barcode', $likeOperator, "%{$search}%")));
        }
        foreach (['category_id', 'brand_id'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, $request->integer($filter));
            }
        }
        if ($request->filled('prints_label')) {
            $query->where('prints_label', $request->boolean('prints_label'));
        }

        $products = $query->orderBy('name')->paginate(24)->withQueryString();
        $categories = ProductCategory::where('company_id', $companyId)->where('is_active', true)->orderBy('name')->get(['id', 'name']);
        $brands = Brand::where('company_id', $companyId)->where('is_active', true)->orderBy('name')->get(['id', 'name']);
        $setting = BranchLabelSetting::firstOrCreate(['company_id' => $companyId, 'branch_id' => $branchId], ['print_destinations' => ['administrator']]);

        return view('labels.index', ['products' => $products, 'categories' => $categories, 'brands' => $brands, 'setting' => $setting, 'templates' => self::TEMPLATES, 'sizes' => self::SIZES]);
    }

    public function updateProduct(Request $request, Product $product)
    {
        $branchId = $this->requireBranch();
        if ($branchId instanceof RedirectResponse) {
            return $branchId;
        }
        abort_unless((int) $product->company_id === (int) session('active_company_id'), 404);
        $product->update(['prints_label' => $request->boolean('prints_label')]);
        return back()->with('success', 'Preferencia de etiqueta actualizada.');
    }

    public function updateSettings(Request $request)
    {
        $branchId = $this->requireBranch();
        if ($branchId instanceof RedirectResponse) {
            return $branchId;
        }
        $data = $request->validate([
            'print_destinations' => ['required', 'array', 'min:1'],
            'print_destinations.*' => ['required', Rule::in(['cashier', 'administrator'])],
            'default_template' => ['required', Rule::in(array_keys(self::TEMPLATES))],
            'default_size' => ['required', Rule::in(array_keys(self::SIZES))],
            'custom_heading' => ['nullable', 'string', 'max:80'],
            'default_print_mode' => ['required', Rule::in(self::PRINT_MODES)],
            'use_custom_size' => ['nullable', 'in:0,1'],
            'custom_width' => ['nullable', 'integer', 'min:10', 'max:200'],
            'custom_height' => ['nullable', 'integer', 'min:10', 'max:200'],
        ]);
        $data['use_custom_size'] = ($data['use_custom_size'] ?? '0') === '1';
        if (!$data['use_custom_size']) {
            $data['custom_width'] = BranchLabelSetting::DEFAULT_WIDTH;
            $data['custom_height'] = BranchLabelSetting::DEFAULT_HEIGHT;
        }
        BranchLabelSetting::updateOrCreate(['company_id' => session('active_company_id'), 'branch_id' => $branchId], $data);
        return back()->with('success', 'Configuración de la sucursal actualizada.');
    }

    public function preview(Request $request, Code128Barcode $barcode)
    {
        $companyId = (int) session('active_company_id');
        $branchId = $this->requireBranch();
        if ($branchId instanceof RedirectResponse) {
            return $branchId;
        }
        $setting = BranchLabelSetting::firstOrNew(['company_id' => $companyId, 'branch_id' => $branchId], ['print_destinations' => ['administrator']]);

        $data = $request->validate([
            'products' => ['required', 'array', 'min:1', 'max:100'],
            'products.*' => ['required', 'integer', 'distinct'],
            'quantities' => ['required', 'array'],
            'quantities.*' => ['nullable', 'integer', 'min:1', 'max:500'],
            'template' => ['required', Rule::in(array_keys(self::TEMPLATES))],
            'size' => ['required', Rule::in(array_keys(self::SIZES))],
            'print_mode' => ['nullable', Rule::in(self::PRINT_MODES)],
            'use_custom_size' => ['nullable', 'in:1'],
            'custom_width' => ['nullable', 'integer', 'min:10', 'max:200'],
            'custom_height' => ['nullable', 'integer', 'min:10', 'max:200'],
            'return_to' => ['nullable', 'string', 'max:32768'],
        ]);

        $products = Product::query()->where('company_id', $companyId)->whereIn('id', $data['products'])->with(['barcodes' => fn ($q) => $q->where('is_active', true)->orderByDesc('is_primary')])->get()->keyBy('id');
        abort_unless($products->count() === count($data['products']), 422);
        $labels = collect($data['products'])->flatMap(function ($id) use ($data, $products, $barcode) {
            $product = $products[$id];
            $quantity = (int) ($data['quantities'][$id] ?? 1);
            return $this->productLabels($product, $quantity, $barcode);
        });
        $returnUrl = route('labels.index', [], false);
        $origin = $data['return_to'] ?? '';
        if (str_starts_with($origin, $returnUrl.'?') || str_starts_with($origin, $returnUrl.'#')) {
            $returnUrl = $origin;
        }

        return $this->renderPrintPreview($labels, $setting, $returnUrl, $data);
    }

    public function fromVerification(Request $request, PurchaseVerification $purchaseVerification, Code128Barcode $barcode)
    {
        $branchId = $this->requireBranch();
        if ($branchId instanceof RedirectResponse) {
            return $branchId;
        }
        abort_unless((int) $purchaseVerification->company_id === (int) session('active_company_id') && (int) $purchaseVerification->branch_id === $branchId, 404);
        abort_unless(in_array($purchaseVerification->status, ['conform', 'closed'], true), 422);
        $items = $purchaseVerification->items()->where('received_quantity', '>', 0)->whereHas('product', fn ($query) => $query->where('company_id', session('active_company_id'))->where('prints_label', true))->with(['product.barcodes' => fn ($query) => $query->where('is_active', true)->orderByDesc('is_primary')])->get();
        if ($items->isEmpty()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['labels' => 'La recepción no contiene productos marcados para imprimir etiqueta.']);
        }
        $setting = BranchLabelSetting::firstOrCreate(['company_id' => session('active_company_id'), 'branch_id' => $branchId], ['print_destinations' => ['administrator']]);
        $labels = $items->flatMap(fn ($item) => $this->productLabels(
            $item->product,
            max(1, (int) floor((float) $item->received_quantity)),
            $barcode,
        ));
        return $this->renderPrintPreview($labels, $setting, route('purchase-verifications.show', $purchaseVerification, false));
    }

    private function renderPrintPreview(Collection $labels, BranchLabelSetting $setting, string $returnUrl, array $options = []): View
    {
        $mode = $options['print_mode'] ?? $setting->default_print_mode ?? 'a4';
        $size = $options['size'] ?? $setting->default_size ?? BranchLabelSetting::DEFAULT_SIZE;
        $isThermal = $mode === 'thermal';

        if ($isThermal && ($options['use_custom_size'] ?? $setting->use_custom_size)) {
            $width = $options['custom_width'] ?? $setting->custom_width ?? BranchLabelSetting::DEFAULT_WIDTH;
            $height = $options['custom_height'] ?? $setting->custom_height ?? BranchLabelSetting::DEFAULT_HEIGHT;
            $size = "{$width}x{$height}";
        }

        [$width, $height] = array_map('intval', explode('x', $size));

        return view('labels.preview', [
            'labels' => $labels,
            'template' => $options['template'] ?? $setting->default_template,
            'setting' => $setting,
            'returnUrl' => $returnUrl,
            'layout' => [
                'isThermal' => $isThermal,
                'width' => $width,
                'height' => $height,
                'pageSize' => $isThermal ? "{$width}mm {$height}mm" : 'A4',
                'pageMargin' => $isThermal ? '0' : '5mm',
                'offset' => '0mm 0mm',
            ],
        ]);
    }

    private function productLabels(Product $product, int $quantity, Code128Barcode $barcode): array
    {
        $code = $product->barcode ?: $product->barcodes->first()?->barcode;

        return array_fill(0, $quantity, ['product' => $product, 'barcode' => $code, 'barcode_svg' => $barcode->svg($code)]);
    }
}
