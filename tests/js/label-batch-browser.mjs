import assert from 'node:assert/strict';

// Supply the catalog Blade source and the rendered print preview with /__fixture_return__ as its return URL.
export async function labelBatchSurvivesNavigation(page, blade, printPreview, { blockStorage = false } = {}) {
    const scripts = [...blade.matchAll(/<script>([\s\S]*?)<\/script>/g)].map(([, script]) =>
        script.replace(/\{\{ route\('productos\.search'[^}]*\) \}\}/g, '/productos-buscar'),
    );
    assert.equal(scripts.length, 3);

    if (blockStorage) {
        await page.addInitScript(() => {
            Object.defineProperty(window, 'sessionStorage', {
                get() { throw new DOMException('Storage blocked', 'SecurityError'); },
            });
        });
    }

    const origin = 'https://labels.example.test';
    const index = '/productos/etiquetas';
    let submitted;

    await page.route(origin + '/**', async route => {
        const url = new URL(route.request().url());
        if (url.pathname === '/productos-buscar') {
            assert.equal(url.searchParams.get('q'), 'Monomero 4');
            return route.fulfill({ json: [{ name: 'Monomero 4 oz', internal_code: 'MONO4' }] });
        }
        if (url.pathname === index + '/vista-previa') {
            assert.equal(route.request().method(), 'POST');
            submitted = new URLSearchParams(route.request().postData());
            const returnUrl = submitted.get('return_to');
            const href = returnUrl.replaceAll('&', '&amp;').replaceAll('"', '&quot;');
            return route.fulfill({
                contentType: 'text/html',
                body: printPreview.replace('/__fixture_return__', () => href),
            });
        }

        const search = url.searchParams.get('search') ?? '';
        const pageNumber = url.searchParams.get('page');
        const filtered = url.searchParams.has('category_id');
        const products = search === 'MONO4' && !pageNumber ? ['42'] : filtered && !pageNumber ? ['17', '42'] : ['17'];
        return route.fulfill({
            contentType: 'text/html',
            body: `<style>.hidden { display:none }</style>
                <form id="labelFilters" method="GET" action="${index}">
                    <input id="label-search" name="search" value="${search}">
                    <div id="label-search-results" class="hidden"></div>
                    <select name="category_id"><option value="">Todas</option><option value="1">Categoria</option></select>
                    <button>Filtrar productos</button>
                </form>
                ${products.map(id => `<input form="labelBatch" type="checkbox" name="products[]" value="${id}">
                    <input form="labelBatch" type="number" name="quantities[${id}]" min="1" max="500" value="1">`).join('')}
                <div id="labelPagination"><a href="${index}?category_id=1&amp;page=2">Pagina 2</a></div>
                <form id="labelBatch" method="POST" action="${index}/vista-previa" data-storage-key="label-batch:1:1:1">
                    <div id="labelBatchSummary" hidden><span id="labelBatchCount"></span>
                        <button id="clearLabelBatch" type="button">Limpiar lote</button></div>
                    <button>Vista previa del lote</button>
                </form>
                ${scripts.map(script => '<script>' + script + '</script>').join('')}`,
        });
    });

    const check = id => page.locator(`input[type="checkbox"][value="${id}"]`);
    const quantity = id => page.locator(`input[name="quantities[${id}]"]`);
    const navigate = (locator, matches) => Promise.all([page.waitForURL(matches), locator.click()]);
    await page.goto(origin + index + '?page=2');
    await check('17').check();
    await quantity('17').fill('4');
    await page.locator('#label-search').fill('Monomero 4');
    await navigate(page.locator('#label-search-results button'), url =>
        url.searchParams.get('search') === 'MONO4' && !url.searchParams.has('page'));
    await check('42').check();
    await quantity('42').fill('3');
    await page.reload();
    assert.equal(await page.locator('#labelBatchCount').textContent(), '2 productos seleccionados');
    assert.equal(await check('42').isChecked(), true);
    assert.equal(await quantity('42').inputValue(), '3');

    await page.locator('#label-search').fill('');
    await page.locator('[name="category_id"]').selectOption('1');
    await navigate(page.getByRole('button', { name: 'Filtrar productos' }), url => url.searchParams.get('category_id') === '1');
    assert.equal(await check('17').isChecked(), true);
    assert.equal(await quantity('17').inputValue(), '4');
    await navigate(page.getByRole('link', { name: 'Pagina 2' }), url => url.searchParams.get('page') === '2');

    await navigate(page.getByRole('button', { name: 'Vista previa del lote' }), url => url.pathname.endsWith('/vista-previa'));
    assert.deepEqual(submitted.getAll('products[]'), ['17', '42']);
    assert.equal(submitted.get('quantities[17]'), '4');
    assert.equal(submitted.get('quantities[42]'), '3');

    const back = page.getByRole('link', { name: 'Regresar' });
    assert.equal(await back.isVisible(), true);
    await page.emulateMedia({ media: 'print' });
    assert.equal(await back.isVisible(), false);
    await page.emulateMedia({ media: 'screen' });
    await navigate(back, url => url.searchParams.get('page') === '2');
    assert.equal(await page.locator('#labelBatchCount').textContent(), '2 productos seleccionados');
    assert.equal(await quantity('17').inputValue(), '4');

    await navigate(page.getByRole('button', { name: 'Vista previa del lote' }), url => url.pathname.endsWith('/vista-previa'));
    assert.deepEqual(submitted.getAll('products[]'), ['17', '42']);
    assert.equal(submitted.get('quantities[17]'), '4');
    assert.equal(submitted.get('quantities[42]'), '3');
}
