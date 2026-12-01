@php
    ['width' => $labelWidth, 'height' => $labelHeight, 'isThermal' => $isThermal] = $layout;
@endphp
<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Vista previa de etiquetas</title>
<style>
:root{--label-width:{{ $labelWidth }}mm;--label-height:{{ $labelHeight }}mm}
*{box-sizing:border-box}
body{margin:0;background:#e2e8f0;font-family:Arial,sans-serif;color:#0f172a}
.toolbar{position:sticky;top:0;z-index:2;display:flex;gap:12px;align-items:center;justify-content:space-between;padding:12px;background:#fff;border-bottom:1px solid #cbd5e1}
.toolbar-actions{display:flex;flex-wrap:wrap;gap:8px}
.toolbar button,.return-link{min-height:44px;border:0;border-radius:10px;background:#D4AF37;color:#000;padding:0 18px;font-weight:700}
.return-link{display:inline-flex;align-items:center;border:1px solid #cbd5e1;background:#fff;color:#0f172a;text-decoration:none}
.sheet{display:grid;grid-template-columns:repeat(auto-fill,var(--label-width));gap:3mm;justify-content:center;padding:5mm}
.label{width:var(--label-width);height:var(--label-height);background:#fff;border:1px dashed #94a3b8;padding:1.5mm;display:flex;flex-direction:column;align-items:center;justify-content:safe center;text-align:center}
.label > *{flex-shrink:0}
.label .name{width:100%;min-height:0;flex-shrink:1;overflow-wrap:anywhere;font-size:10pt;font-weight:700;line-height:1.1}
.name span{display:block}
.price{font-size:min(15pt,calc(var(--label-height) * .19),calc(var(--label-width) * .11));font-weight:900;line-height:1.1;white-space:nowrap}
.barcode{width:100%;margin-top:min(1mm,calc(var(--label-height) * .025))}
.label-barcode{display:block;width:100%;height:min(9mm,calc(var(--label-height) * .27))}
.code{font-size:min(7pt,calc(var(--label-height) * .10));line-height:1.1;letter-spacing:.08em;overflow-wrap:anywhere}
.barcode_large .label-barcode{height:min(14mm,calc(var(--label-height) * .60))}
.price_large .price{font-size:24pt}
.sku .code{font-size:16pt;font-weight:800}
.meta{font-size:12px;color:#475569}

@media screen{
    .sheet.thermal-strip{display:flex;flex-direction:column;align-items:center;gap:0;border:2px dashed #94a3b8;border-radius:8px;padding:4mm;background:#f8fafc;overflow-x:auto}
    .sheet.thermal-strip .label{border:none;border-bottom:1px dashed #cbd5e1;flex-shrink:0}
    .sheet.thermal-strip .label:last-child{border-bottom:none}
}
@media screen and (max-width:767px){.toolbar{align-items:flex-start;flex-direction:column}.sheet{justify-content:start;overflow-x:auto}}

@media print{
    @page { size: {{ $layout['pageSize'] }}; margin: {{ $layout['pageMargin'] }} }
    @if($isThermal)
    .sheet.thermal-strip{display:block}
    .thermal-strip .label:not(:last-child){break-after:page}
    @endif
    body{background:#fff}
    .toolbar{display:none}
    .sheet{padding:0;gap:0;justify-content:start}
    .label{border:0;break-inside:avoid;translate:{{ $layout['offset'] }}}
}

</style></head><body>
<div class="toolbar"><div><strong>{{ $labels->count() }} etiquetas · {{ $labelWidth }} × {{ $labelHeight }} mm</strong>@if($isThermal)<span class="ml-2 inline-flex items-center rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-[#B1922D]">Térmica</span>@endif<div class="meta">Destino: {{ collect($setting?->print_destinations ?? [])->map(fn($d)=>$d==='cashier'?'Cajero':'Administrador')->join(' y ') ?: 'Sin configurar' }}</div></div><div class="toolbar-actions"><a class="return-link" href="{{ $returnUrl }}">Regresar</a><button onclick="window.print()">Imprimir</button></div></div>
<main class="sheet{{ $isThermal ? ' thermal-strip' : '' }}" data-responsive="360 768 1280">@foreach($labels as $label)<article class="label {{ $template }}">
@if(in_array($template,['name_price','name_price_barcode','custom_simple']))<div class="name"><span>{{ $template==='custom_simple' && $setting?->custom_heading ? $setting->custom_heading.' · ' : '' }}{{ $label['product']->name }}</span></div>@endif
@if(in_array($template,['name_price','name_price_barcode','price_large','custom_simple']))<div class="price">₡{{ number_format($label['product']->sale_price,2,',','.') }}</div>@endif
@if(in_array($template,['name_price_barcode','barcode_large']) && $label['barcode_svg'])<div class="barcode">{!! $label['barcode_svg'] !!}<div class="code">{{ $label['barcode'] }}</div></div>@elseif($template==='sku')<div class="code">{{ $label['product']->internal_code }}</div>@elseif(in_array($template,['name_price_barcode','barcode_large']))<div class="code">Sin código de barras</div>@endif
</article>@endforeach</main>
<script>
(() => {
    const fittedSizes = new Map();
    document.querySelectorAll('.name').forEach(name => {
        const text = name.firstElementChild;
        const style = getComputedStyle(name);
        if (text.offsetHeight <= name.clientHeight && text.offsetHeight <= 2 * parseFloat(style.lineHeight) + 1) return;

        const key = JSON.stringify([name.clientWidth, name.clientHeight, text.textContent]);
        if (fittedSizes.has(key)) {
            name.style.fontSize = fittedSizes.get(key);
            return;
        }

        let size = parseFloat(style.fontSize);
        do {
            size = Math.max(1, size - 0.5);
            name.style.fontSize = `${size}px`;
        } while (size > 1 && (text.offsetHeight > name.clientHeight || text.offsetHeight > 2 * parseFloat(style.lineHeight) + 1));
        fittedSizes.set(key, name.style.fontSize);
    });
})();
</script>
<script>
(() => {
    const link = document.querySelector('.return-link');
    if (!link) return;
    link.addEventListener('click', event => {
        event.preventDefault();
        try {
            Object.keys(sessionStorage)
                .filter(key => key.startsWith('label-batch:'))
                .forEach(key => sessionStorage.removeItem(key));
        } catch (error) {}
        const url = new URL(link.href, window.location.href);
        url.hash = '';
        window.location.assign(url);
    });
})();
</script>
</body></html>
