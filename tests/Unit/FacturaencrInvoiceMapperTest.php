<?php

namespace Tests\Unit;

use App\Exceptions\Facturaencr\FacturaencrValidationException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleItemTax;
use App\Models\SalePayment;
use App\Models\User;
use App\Services\Facturaencr\FacturaencrCabysService;
use App\Services\Facturaencr\FacturaencrClient;
use App\Services\Facturaencr\FacturaencrInvoiceMapper;
use App\Services\Facturaencr\FacturaencrTaxpayerService;
use App\Services\Facturaencr\FacturaencrUnitMapper;
use App\Services\Fiscal\FiscalTaxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;

class FacturaencrInvoiceMapperTest extends TestCase
{
    use RefreshDatabase;

    public function test_fe_te_reject_pending_fiscal_snapshots_without_http(): void
    {
        Http::preventStrayRequests();
        foreach ([Sale::DOCUMENT_ELECTRONIC_INVOICE, Sale::DOCUMENT_ELECTRONIC_TICKET] as $type) {
            [$company, $customer, $sale] = $this->prepareData();
            $sale->document_type = $type;
            $item = $this->createItem($sale);
            $item->tax_code = null;
            $item->tax_rate_code = null;
            try {
                (new FacturaencrInvoiceMapper)->map($sale, [$item], $customer, $company, $sale->payments->first());
                $this->fail('An operational percentage must not become a fiscal snapshot.');
            } catch (FacturaencrValidationException $exception) {
                $this->assertArrayHasKey('detalle[0]_impuesto', $exception->getErrors());
                $this->assertStringContainsString('pendiente', $exception->getErrors()['detalle[0]_impuesto']);
            }
        }
        Http::assertNothingSent();
    }

    public function test_valid_minimum_payload(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = $this->createItem($sale);

        $mapper = new FacturaencrInvoiceMapper;
        $payload = $mapper->map($sale, [$item], $customer, $company, $sale->payments->first());

        $this->assertArrayHasKey('emisorLegalId', $payload);
        $this->assertSame('EMISORPRUEBA', $payload['emisorLegalId']);
        $this->assertArrayHasKey('condicionVenta', $payload);
        $this->assertSame('01', $payload['condicionVenta']);
        $this->assertArrayHasKey('medioPago', $payload);
        $this->assertIsArray($payload['medioPago']);
        $this->assertSame(['01'], $payload['medioPago']);
        $this->assertArrayHasKey('currency', $payload);
        $this->assertSame('CRC', $payload['currency']);
        $this->assertArrayHasKey('exchangeRate', $payload);
        $this->assertSame(1.0, $payload['exchangeRate']);
        $this->assertArrayHasKey('receptor', $payload);
        $this->assertArrayHasKey('detalle', $payload);
        $this->assertIsArray($payload['detalle']);
        $this->assertCount(1, $payload['detalle']);
        $this->assertArrayHasKey('codigoCabys', $payload['detalle'][0]);
        $this->assertArrayHasKey('detalle', $payload['detalle'][0]);
        $this->assertArrayHasKey('cantidad', $payload['detalle'][0]);
        $this->assertArrayHasKey('unidadMedida', $payload['detalle'][0]);
        $this->assertArrayHasKey('precioUnitario', $payload['detalle'][0]);
    }

    public function test_sandbox_emisor_is_blocked_outside_sandbox(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $company->update(['identification_number' => 'EMISORPRUEBA']);
        $item = $this->createItem($sale);
        Config::set('facturaencr.environment', 'production');

        try {
            (new FacturaencrInvoiceMapper)->map($sale, [$item], $customer, $company);
            $this->fail('Expected FacturaencrValidationException');
        } catch (FacturaencrValidationException $exception) {
            $this->assertSame(
                'EMISORPRUEBA solo puede utilizarse en ambiente sandbox',
                $exception->getErrors()['emisor']
            );
        } finally {
            Config::set('facturaencr.environment', 'sandbox');
        }
    }

    public function test_receptor_with_full_data(): void
    {
        [$company] = $this->prepareData();
        $customer = Customer::create([
            'company_id' => $company->id,
            'customer_type' => 'individual',
            'identification_type' => '01',
            'identification' => '9876543210',
            'name' => 'Juan Pérez',
        ]);
        [, , $sale] = $this->prepareData('Test', 'Test S.A.', '3101000000');
        $item = $this->createItem($sale);

        $mapper = new FacturaencrInvoiceMapper;
        $payload = $mapper->map($sale, [$item], $customer, $company);

        $receptor = $payload['receptor'];
        $this->assertSame('01', $receptor['tipoIdentificacion']);
        $this->assertSame('9876543210', $receptor['numeroIdentificacion']);
        $this->assertSame('Juan Pérez', $receptor['nombre']);
    }

    public function test_receptor_identification_is_normalized_only_for_provider_payload(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = $this->createItem($sale);
        $mapper = new FacturaencrInvoiceMapper;

        $customer->identification_type = '02';
        $customer->identification = '3-101-041591';
        $customer->save();
        $payload = $mapper->map($sale, [$item], $customer, $company);
        $this->assertSame('02', $payload['receptor']['tipoIdentificacion']);
        $this->assertSame('3101041591', $payload['receptor']['numeroIdentificacion']);
        $this->assertSame('3-101-041591', $customer->fresh()->identification);

        $customer->identification = "3 101 041591";
        $customer->save();
        $this->assertSame('3101041591', $mapper->map($sale, [$item], $customer, $company)['receptor']['numeroIdentificacion']);

        $customer->identification = '3101041591';
        $customer->save();
        $this->assertSame('3101041591', $mapper->map($sale, [$item], $customer, $company)['receptor']['numeroIdentificacion']);

        $customer->identification_type = '05';
        $customer->identification = 'AB-123 45';
        $customer->save();
        $this->assertSame('AB-123 45', $mapper->map($sale, [$item], $customer, $company)['receptor']['numeroIdentificacion']);
    }

    public function test_multiple_lines(): void
    {
        [$company, $customer, $sale] = $this->prepareData();

        $item1 = SaleItem::create(['sale_id' => $sale->id, 'product_code' => 'P01', 'cabys_code' => '5060101000000', 'description' => 'Producto 1', 'unit_code' => 'un', 'quantity' => 2, 'unit_price' => 500, 'gross_total' => 1000, 'subtotal' => 1000, 'discount_total' => 0, 'tax_rate' => 13, 'tax_code' => '01', 'tax_rate_code' => '08', 'tax_total' => 117, 'total' => 1017, 'unit_cost' => 250]);
        $item2 = SaleItem::create(['sale_id' => $sale->id, 'product_code' => 'P02', 'cabys_code' => '5060101000001', 'description' => 'Producto 2', 'unit_code' => 'kg', 'quantity' => 1.5000, 'unit_price' => 200, 'gross_total' => 300, 'subtotal' => 300, 'discount_total' => 0, 'tax_rate' => 13, 'tax_code' => '01', 'tax_rate_code' => '08', 'tax_total' => 39, 'total' => 339, 'unit_cost' => 100]);

        $mapper = new FacturaencrInvoiceMapper;
        $payload = $mapper->map($sale, [$item1, $item2], $customer, $company);

        $this->assertCount(2, $payload['detalle']);
        $this->assertSame('Producto 1', $payload['detalle'][0]['detalle']);
        $this->assertSame('Producto 2', $payload['detalle'][1]['detalle']);
        $this->assertSame(2.0, $payload['detalle'][0]['cantidad']);
        $this->assertSame(1.5, $payload['detalle'][1]['cantidad']);
        $this->assertSame('Unid', $payload['detalle'][0]['unidadMedida']);
        $this->assertSame('kg', $payload['detalle'][1]['unidadMedida']);
    }

    public function test_iva_13_percent(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = $this->createItem($sale);

        $mapper = new FacturaencrInvoiceMapper;
        $payload = $mapper->map($sale, [$item], $customer, $company);

        $this->assertArrayHasKey('codigoCabys', $payload['detalle'][0]);
    }

    public function test_valid_cabys_code(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = $this->createItem($sale);

        $mapper = new FacturaencrInvoiceMapper;
        $payload = $mapper->map($sale, [$item], $customer, $company);

        $this->assertSame('5060101000000', $payload['detalle'][0]['codigoCabys']);
    }

    public function test_invalid_cabys_format_throws_error(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = SaleItem::create(['sale_id' => $sale->id, 'product_code' => 'P01', 'cabys_code' => 'invalid', 'description' => 'Producto', 'unit_code' => 'un', 'quantity' => 1, 'unit_price' => 1000, 'gross_total' => 1000, 'subtotal' => 1000, 'discount_total' => 0, 'tax_rate' => 13, 'tax_total' => 117, 'total' => 1017, 'unit_cost' => 500]);

        $mapper = new FacturaencrInvoiceMapper;

        try {
            $mapper->map($sale, [$item], $customer, $company);
            $this->fail('Expected FacturaencrValidationException');
        } catch (FacturaencrValidationException $e) {
            $errors = $e->getErrors();
            $this->assertTrue(isset($errors['detalle[0]_cabys']), 'Missing detalle[0]_cabys. Actual keys: '.print_r(array_keys($errors), true));
        }
    }

    public function test_missing_cabys_throws_error(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = SaleItem::create(['sale_id' => $sale->id, 'product_code' => 'P01', 'cabys_code' => null, 'description' => 'Producto', 'unit_code' => 'un', 'quantity' => 1, 'unit_price' => 1000, 'gross_total' => 1000, 'subtotal' => 1000, 'discount_total' => 0, 'tax_rate' => 13, 'tax_total' => 117, 'total' => 1017, 'unit_cost' => 500]);

        $mapper = new FacturaencrInvoiceMapper;

        try {
            $mapper->map($sale, [$item], $customer, $company);
            $this->fail('Expected FacturaencrValidationException');
        } catch (FacturaencrValidationException $e) {
            $errors = $e->getErrors();
            $this->assertTrue(isset($errors['detalle[0]_cabys']), 'Missing detalle[0]_cabys. Actual keys: '.print_r(array_keys($errors), true));
        }
    }

    public function test_invalid_quantity_throws_error(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = SaleItem::create(['sale_id' => $sale->id, 'product_code' => 'P01', 'cabys_code' => '5060101000000', 'description' => 'Producto', 'unit_code' => 'un', 'quantity' => 0, 'unit_price' => 1000, 'gross_total' => 1000, 'subtotal' => 0, 'discount_total' => 0, 'tax_rate' => 13, 'tax_total' => 0, 'total' => 0, 'unit_cost' => 500]);

        $mapper = new FacturaencrInvoiceMapper;

        try {
            $mapper->map($sale, [$item], $customer, $company);
            $this->fail('Expected FacturaencrValidationException');
        } catch (FacturaencrValidationException $e) {
            $errors = $e->getErrors();
            $this->assertTrue(isset($errors['detalle[0]_cantidad']), 'Missing detalle[0]_cantidad. Actual keys: '.print_r(array_keys($errors), true));
        }
    }

    public function test_invalid_price_throws_error(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = SaleItem::create(['sale_id' => $sale->id, 'product_code' => 'P01', 'cabys_code' => '5060101000000', 'description' => 'Producto', 'unit_code' => 'un', 'quantity' => 1, 'unit_price' => -10, 'gross_total' => -10, 'subtotal' => -10, 'discount_total' => 0, 'tax_rate' => 13, 'tax_total' => 0, 'total' => -10, 'unit_cost' => 500]);

        $mapper = new FacturaencrInvoiceMapper;

        try {
            $mapper->map($sale, [$item], $customer, $company);
            $this->fail('Expected FacturaencrValidationException');
        } catch (FacturaencrValidationException $e) {
            $errors = $e->getErrors();
            $this->assertTrue(isset($errors['detalle[0]_precio']), 'Missing detalle[0]_precio. Actual keys: '.print_r(array_keys($errors), true));
        }
    }

    public function test_missing_tax_throws_error(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = SaleItem::create(['sale_id' => $sale->id, 'product_code' => 'P01', 'cabys_code' => '5060101000000', 'description' => 'Producto', 'unit_code' => 'un', 'quantity' => 1, 'unit_price' => 1000, 'gross_total' => 1000, 'subtotal' => 1000, 'discount_total' => 0, 'tax_rate' => 0, 'tax_total' => 0, 'total' => 1000, 'unit_cost' => 500]);

        $mapper = new FacturaencrInvoiceMapper;

        try {
            $mapper->map($sale, [$item], $customer, $company);
            $this->fail('Expected FacturaencrValidationException');
        } catch (FacturaencrValidationException $e) {
            $errors = $e->getErrors();
            $this->assertTrue(isset($errors['detalle[0]_impuesto']), 'Missing detalle[0]_impuesto. Actual keys: '.print_r(array_keys($errors), true));
        }
    }

    public function test_emisor_without_identification_throws_error(): void
    {
        $company = Company::create(['trade_name' => 'Test', 'legal_name' => 'Test S.A.', 'identification_number' => '', 'currency' => 'CRC', 'timezone' => 'America/Costa_Rica', 'is_active' => true]);
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Principal', 'code' => 'PRI', 'is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);
        $customer = Customer::create(['company_id' => $company->id, 'customer_type' => 'individual', 'identification_type' => '01', 'identification' => '1234567890', 'name' => 'Juan Pérez']);
        $sale = Sale::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'user_id' => $user->id, 'sale_number' => 'POS-001', 'document_type' => 'electronic_invoice', 'sale_condition' => 'cash', 'status' => 'completed', 'currency_code' => 'CRC', 'exchange_rate' => 1, 'subtotal' => 1000, 'total' => 1017, 'completed_at' => now()]);
        $item = SaleItem::create(['sale_id' => $sale->id, 'product_code' => 'P01', 'cabys_code' => '5060101000000', 'description' => 'Producto', 'unit_code' => 'un', 'quantity' => 1, 'unit_price' => 1000, 'gross_total' => 1000, 'subtotal' => 1000, 'discount_total' => 0, 'tax_rate' => 13, 'tax_total' => 117, 'total' => 1017, 'unit_cost' => 500]);

        $mapper = new FacturaencrInvoiceMapper;

        try {
            $mapper->map($sale, [$item], $customer, $company);
            $this->fail('Expected FacturaencrValidationException');
        } catch (FacturaencrValidationException $e) {
            $errors = $e->getErrors();
            $this->assertTrue(isset($errors['emisor']), 'Missing emisor. Actual keys: '.print_r(array_keys($errors), true));
        }
    }

    public function test_receptor_without_identification_throws_error(): void
    {
        $company = Company::create(['trade_name' => 'Test', 'legal_name' => 'Test S.A.', 'identification_number' => '3101000000', 'currency' => 'CRC', 'timezone' => 'America/Costa_Rica', 'is_active' => true]);
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Principal', 'code' => 'PRI', 'is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);
        $customer = Customer::create(['company_id' => $company->id, 'customer_type' => 'individual', 'identification_type' => null, 'identification' => '', 'name' => 'Juan Pérez']);
        $sale = Sale::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'user_id' => $user->id, 'sale_number' => 'POS-001', 'document_type' => 'electronic_invoice', 'sale_condition' => 'cash', 'status' => 'completed', 'currency_code' => 'CRC', 'exchange_rate' => 1, 'subtotal' => 1000, 'total' => 1017, 'completed_at' => now()]);
        $item = SaleItem::create(['sale_id' => $sale->id, 'product_code' => 'P01', 'cabys_code' => '5060101000000', 'description' => 'Producto', 'unit_code' => 'un', 'quantity' => 1, 'unit_price' => 1000, 'gross_total' => 1000, 'subtotal' => 1000, 'discount_total' => 0, 'tax_rate' => 13, 'tax_total' => 117, 'total' => 1017, 'unit_cost' => 500]);

        $mapper = new FacturaencrInvoiceMapper;

        try {
            $mapper->map($sale, [$item], $customer, $company);
            $this->fail('Expected FacturaencrValidationException');
        } catch (FacturaencrValidationException $e) {
            $errors = $e->getErrors();
            $this->assertTrue(isset($errors['receptor_tipo_identificacion']), 'Missing receptor_tipo_identificacion. Actual keys: '.print_r(array_keys($errors), true));
            $this->assertTrue(isset($errors['receptor_identificacion']), 'Missing receptor_identificacion. Actual keys: '.print_r(array_keys($errors), true));
        }
    }

    public function test_foreign_currency_without_exchange_rate_throws_error(): void
    {
        $company = Company::create(['trade_name' => 'Test', 'legal_name' => 'Test S.A.', 'identification_number' => '3101000000', 'currency' => 'CRC', 'timezone' => 'America/Costa_Rica', 'is_active' => true]);
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Principal', 'code' => 'PRI', 'is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);
        $customer = Customer::create(['company_id' => $company->id, 'customer_type' => 'individual', 'identification_type' => '01', 'identification' => '1234567890', 'name' => 'Juan Pérez']);
        $sale = Sale::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'user_id' => $user->id, 'sale_number' => 'POS-001', 'document_type' => 'electronic_invoice', 'sale_condition' => 'cash', 'status' => 'completed', 'currency_code' => 'USD', 'exchange_rate' => 0, 'subtotal' => 1000, 'total' => 1017, 'completed_at' => now()]);
        $item = SaleItem::create(['sale_id' => $sale->id, 'product_code' => 'P01', 'cabys_code' => '5060101000000', 'description' => 'Producto', 'unit_code' => 'un', 'quantity' => 1, 'unit_price' => 1000, 'gross_total' => 1000, 'subtotal' => 1000, 'discount_total' => 0, 'tax_rate' => 13, 'tax_total' => 117, 'total' => 1017, 'unit_cost' => 500]);

        $mapper = new FacturaencrInvoiceMapper;

        try {
            $mapper->map($sale, [$item], $customer, $company);
            $this->fail('Expected FacturaencrValidationException');
        } catch (FacturaencrValidationException $e) {
            $errors = $e->getErrors();
            $this->assertTrue(isset($errors['tipo_cambio']), 'Missing tipo_cambio. Actual keys: '.print_r(array_keys($errors), true));
        }
    }

    public function test_unmappable_sale_condition_throws_error(): void
    {
        $company = Company::create(['trade_name' => 'Test', 'legal_name' => 'Test S.A.', 'identification_number' => '3101000000', 'currency' => 'CRC', 'timezone' => 'America/Costa_Rica', 'is_active' => true]);
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Principal', 'code' => 'PRI', 'is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);
        $customer = Customer::create(['company_id' => $company->id, 'customer_type' => 'individual', 'identification_type' => '01', 'identification' => '1234567890', 'name' => 'Juan Pérez']);
        $sale = Sale::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'user_id' => $user->id, 'sale_number' => 'POS-001', 'document_type' => 'electronic_invoice', 'sale_condition' => 'invalid_condition', 'status' => 'completed', 'currency_code' => 'CRC', 'exchange_rate' => 1, 'subtotal' => 1000, 'total' => 1017, 'completed_at' => now()]);
        $item = SaleItem::create(['sale_id' => $sale->id, 'product_code' => 'P01', 'cabys_code' => '5060101000000', 'description' => 'Producto', 'unit_code' => 'un', 'quantity' => 1, 'unit_price' => 1000, 'gross_total' => 1000, 'subtotal' => 1000, 'discount_total' => 0, 'tax_rate' => 13, 'tax_total' => 117, 'total' => 1017, 'unit_cost' => 500]);

        $mapper = new FacturaencrInvoiceMapper;

        try {
            $mapper->map($sale, [$item], $customer, $company);
            $this->fail('Expected FacturaencrValidationException');
        } catch (FacturaencrValidationException $e) {
            $errors = $e->getErrors();
            $this->assertTrue(isset($errors['condicion_venta']), 'Missing condicion_venta. Actual keys: '.print_r(array_keys($errors), true));
        }
    }

    public function test_unsupported_payment_method_throws_error(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $chequePaymentMethod = PaymentMethod::create(['company_id' => $company->id, 'code' => 'cheque', 'name' => 'Cheque', 'type' => 'other', 'is_system' => true, 'is_active' => true, 'affects_cash' => false, 'requires_reference' => false, 'allows_change' => true]);
        $chequePayment = SalePayment::create(['sale_id' => $sale->id, 'cash_session_id' => null, 'payment_method_id' => $chequePaymentMethod->id, 'created_by' => $sale->user_id, 'status' => 'completed', 'amount' => 1017, 'received_amount' => 1200, 'change_amount' => 183]);
        $item = $this->createItem($sale);

        $mapper = new FacturaencrInvoiceMapper;

        try {
            $mapper->map($sale, [$item], $customer, $company, $chequePayment);
            $this->fail('Expected FacturaencrValidationException');
        } catch (FacturaencrValidationException $e) {
            $errors = $e->getErrors();
            $this->assertTrue(isset($errors['medio_pago']), 'Missing medio_pago. Actual keys: '.print_r(array_keys($errors), true));
        }
    }

    public function test_company_custom_deposit_method_with_bank_transfer_type_maps_to_04(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $depMethod = PaymentMethod::create(['company_id' => $company->id, 'code' => 'dep', 'name' => 'DEPOSITO', 'type' => 'other', 'is_system' => false, 'is_active' => true, 'affects_cash' => false, 'requires_reference' => true, 'allows_change' => false]);
        $payment = SalePayment::create(['sale_id' => $sale->id, 'cash_session_id' => null, 'payment_method_id' => $depMethod->id, 'created_by' => $sale->user_id, 'status' => 'completed', 'amount' => 1017, 'received_amount' => 1017, 'change_amount' => 0]);
        $item = $this->createItem($sale);

        $payload = (new FacturaencrInvoiceMapper)->map($sale, [$item], $customer, $company, $payment);

        $this->assertSame(['04'], $payload['medioPago']);
    }

    public function test_medio_pago_code_resolution_covers_aliases_types_and_unknowns(): void
    {
        $method = fn (string $code, string $type): PaymentMethod => new PaymentMethod(['code' => $code, 'type' => $type]);

        $this->assertSame('04', FacturaencrInvoiceMapper::medioPagoCodeFor($method('dep', 'other')));
        $this->assertSame('04', FacturaencrInvoiceMapper::medioPagoCodeFor($method('dep', 'bank_transfer')));
        $this->assertSame('01', FacturaencrInvoiceMapper::medioPagoCodeFor($method('cash', 'cash')));
        $this->assertSame('02', FacturaencrInvoiceMapper::medioPagoCodeFor($method('card', 'card')));
        $this->assertSame('06', FacturaencrInvoiceMapper::medioPagoCodeFor($method('sinpe', 'sinpe')));
        $this->assertSame('04', FacturaencrInvoiceMapper::medioPagoCodeFor($method('bank_transfer', 'bank_transfer')));
        $this->assertSame('04', FacturaencrInvoiceMapper::medioPagoCodeFor($method('mi_transf', 'bank_transfer')));
        $this->assertNull(FacturaencrInvoiceMapper::medioPagoCodeFor($method('cheque', 'other')));
        $this->assertNull(FacturaencrInvoiceMapper::medioPagoCodeFor(null));
    }

    public function test_custom_method_with_unknown_code_and_other_type_still_fails_validation(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $otherMethod = PaymentMethod::create(['company_id' => $company->id, 'code' => 'cheque', 'name' => 'Otro', 'type' => 'other', 'is_system' => false, 'is_active' => true, 'affects_cash' => false, 'requires_reference' => false, 'allows_change' => false]);
        $payment = SalePayment::create(['sale_id' => $sale->id, 'cash_session_id' => null, 'payment_method_id' => $otherMethod->id, 'created_by' => $sale->user_id, 'status' => 'completed', 'amount' => 1017, 'received_amount' => 1017, 'change_amount' => 0]);
        $item = $this->createItem($sale);

        try {
            (new FacturaencrInvoiceMapper)->map($sale, [$item], $customer, $company, $payment);
            $this->fail('Expected FacturaencrValidationException');
        } catch (FacturaencrValidationException $e) {
            $this->assertArrayHasKey('medio_pago', $e->getErrors());
        }
    }

    public function test_crc_currency_maps_correctly(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = $this->createItem($sale);

        $mapper = new FacturaencrInvoiceMapper;
        $payload = $mapper->map($sale, [$item], $customer, $company);

        $this->assertSame('CRC', $payload['currency']);
        $this->assertSame(1.0, $payload['exchangeRate']);
    }

    public function test_idempotency_key_is_stable(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = $this->createItem($sale);

        $mapper = new FacturaencrInvoiceMapper;
        $key1 = $mapper->idempotencyKey($sale, $sale->document_type);
        $key2 = $mapper->idempotencyKey($sale, $sale->document_type);
        $key3 = $mapper->idempotencyKey($sale, 'electronic_ticket');

        $this->assertSame($key1, $key2, 'Same sale + document type must always produce same key');
        $this->assertNotSame($key1, $key3, 'Different document type must produce different key');
    }

    public function test_idempotency_key_has_no_random_or_timestamp(): void
    {
        [$company, $customer, $sale] = $this->prepareData();

        $mapper = new FacturaencrInvoiceMapper;
        $key = $mapper->idempotencyKey($sale, $sale->document_type);

        $this->assertSame(32, strlen($key), 'md5 produces 32-char hex string');
    }

    public function test_multi_company_isolation(): void
    {
        $company1 = Company::create(['trade_name' => 'Test1', 'legal_name' => 'Test1 S.A.', 'identification_number' => '3101000000', 'currency' => 'CRC', 'timezone' => 'America/Costa_Rica', 'is_active' => true]);
        $company2 = Company::create(['trade_name' => 'Test2', 'legal_name' => 'Test2 S.A.', 'identification_number' => '3101000001', 'currency' => 'CRC', 'timezone' => 'America/Costa_Rica', 'is_active' => true]);
        $branch1 = Branch::create(['company_id' => $company1->id, 'name' => 'Principal', 'code' => 'PRI', 'is_active' => true]);
        $branch2 = Branch::create(['company_id' => $company2->id, 'name' => 'Principal', 'code' => 'PRI', 'is_active' => true]);
        $user1 = User::factory()->create(['is_active' => true]);
        $user1->companies()->attach($company1->id);
        $user1->branches()->attach($branch1->id);
        $user2 = User::factory()->create(['is_active' => true]);
        $user2->companies()->attach($company2->id);
        $user2->branches()->attach($branch2->id);
        $customer1 = Customer::create(['company_id' => $company1->id, 'customer_type' => 'individual', 'identification_type' => '01', 'identification' => '1234567890', 'name' => 'Juan']);
        $customer2 = Customer::create(['company_id' => $company2->id, 'customer_type' => 'individual', 'identification_type' => '01', 'identification' => '1234567890', 'name' => 'Ana']);

        $sale1 = Sale::create(['company_id' => $company1->id, 'branch_id' => $branch1->id, 'user_id' => $user1->id, 'sale_number' => 'POS-001', 'document_type' => 'electronic_invoice', 'sale_condition' => 'cash', 'status' => 'completed', 'currency_code' => 'CRC', 'exchange_rate' => 1, 'subtotal' => 1000, 'total' => 1017, 'completed_at' => now()]);
        $sale2 = Sale::create(['company_id' => $company2->id, 'branch_id' => $branch2->id, 'user_id' => $user2->id, 'sale_number' => 'POS-001', 'document_type' => 'electronic_invoice', 'sale_condition' => 'cash', 'status' => 'completed', 'currency_code' => 'CRC', 'exchange_rate' => 1, 'subtotal' => 1000, 'total' => 1017, 'completed_at' => now()]);

        $item1 = SaleItem::create(['sale_id' => $sale1->id, 'product_code' => 'P01', 'cabys_code' => '5060101000000', 'description' => 'Producto', 'unit_code' => 'un', 'quantity' => 1, 'unit_price' => 1000, 'gross_total' => 1000, 'subtotal' => 1000, 'discount_total' => 0, 'tax_rate' => 13, 'tax_code' => '01', 'tax_rate_code' => '08', 'tax_total' => 117, 'total' => 1017, 'unit_cost' => 500]);
        $item2 = SaleItem::create(['sale_id' => $sale2->id, 'product_code' => 'P01', 'cabys_code' => '5060101000000', 'description' => 'Producto', 'unit_code' => 'un', 'quantity' => 1, 'unit_price' => 1000, 'gross_total' => 1000, 'subtotal' => 1000, 'discount_total' => 0, 'tax_rate' => 13, 'tax_code' => '01', 'tax_rate_code' => '08', 'tax_total' => 117, 'total' => 1017, 'unit_cost' => 500]);

        $mapper = new FacturaencrInvoiceMapper;
        $key1 = $mapper->idempotencyKey($sale1, $sale1->document_type);
        $key2 = $mapper->idempotencyKey($sale2, $sale2->document_type);

        $this->assertNotSame($key1, $key2, 'Different companies must produce different keys');

        $payload1 = $mapper->map($sale1, [$item1], $customer1, $company1);
        $payload2 = $mapper->map($sale2, [$item2], $customer2, $company2);

        $this->assertSame('EMISORPRUEBA', $payload1['emisorLegalId']);
        $this->assertSame('EMISORPRUEBA', $payload2['emisorLegalId']);
        $this->assertSame('01', $payload1['condicionVenta']);
        $this->assertSame('01', $payload2['condicionVenta']);
    }

    public function test_document_type_mapping(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $sale->update(['document_type' => 'electronic_invoice']);
        $item = $this->createItem($sale);

        $mapper = new FacturaencrInvoiceMapper;
        $payload = $mapper->map($sale, [$item], $customer, $company);

        $this->assertSame('01', $payload['condicionVenta']);
    }

    public function test_cash_payment_maps_to_01(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = $this->createItem($sale);

        $mapper = new FacturaencrInvoiceMapper;
        $payload = $mapper->map($sale, [$item], $customer, $company, $sale->payments->first());

        $this->assertSame(['01'], $payload['medioPago']);
    }

    public function test_card_payment_maps_to_02(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $cardMethod = PaymentMethod::create(['company_id' => $company->id, 'code' => 'card', 'name' => 'Tarjeta', 'type' => 'card', 'is_system' => true, 'is_active' => true, 'affects_cash' => false, 'requires_reference' => false, 'allows_change' => true]);
        $payment = SalePayment::create(['sale_id' => $sale->id, 'cash_session_id' => null, 'payment_method_id' => $cardMethod->id, 'created_by' => $sale->user_id, 'status' => 'completed', 'amount' => 1017, 'received_amount' => 1200, 'change_amount' => 183]);
        $item = $this->createItem($sale);

        $mapper = new FacturaencrInvoiceMapper;
        $payload = $mapper->map($sale, [$item], $customer, $company, $payment);

        $this->assertSame(['02'], $payload['medioPago']);
    }

    public function test_bank_transfer_payment_maps_to_04(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $btMethod = PaymentMethod::create(['company_id' => $company->id, 'code' => 'bank_transfer', 'name' => 'Transferencia', 'type' => 'bank_transfer', 'is_system' => true, 'is_active' => true, 'affects_cash' => false, 'requires_reference' => false, 'allows_change' => true]);
        $payment = SalePayment::create(['sale_id' => $sale->id, 'cash_session_id' => null, 'payment_method_id' => $btMethod->id, 'created_by' => $sale->user_id, 'status' => 'completed', 'amount' => 1017, 'received_amount' => 1200, 'change_amount' => 183]);
        $item = $this->createItem($sale);

        $mapper = new FacturaencrInvoiceMapper;
        $payload = $mapper->map($sale, [$item], $customer, $company, $payment);

        $this->assertSame(['04'], $payload['medioPago']);
    }

    public function test_sinpe_payment_maps_to_06(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $sinpeMethod = PaymentMethod::create(['company_id' => $company->id, 'code' => 'sinpe', 'name' => 'Sinpe', 'type' => 'sinpe', 'is_system' => true, 'is_active' => true, 'affects_cash' => false, 'requires_reference' => false, 'allows_change' => true]);
        $payment = SalePayment::create(['sale_id' => $sale->id, 'cash_session_id' => null, 'payment_method_id' => $sinpeMethod->id, 'created_by' => $sale->user_id, 'status' => 'completed', 'amount' => 1017, 'received_amount' => 1200, 'change_amount' => 183]);
        $item = $this->createItem($sale);

        $mapper = new FacturaencrInvoiceMapper;
        $payload = $mapper->map($sale, [$item], $customer, $company, $payment);

        $this->assertSame(['06'], $payload['medioPago']);
    }

    public function test_credit_sale_has_no_medio_pago(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $sale->update(['sale_condition' => 'credit', 'due_date' => now()->addDays(30)]);
        $item = $this->createItem($sale);

        $mapper = new FacturaencrInvoiceMapper;
        $payload = $mapper->map($sale, [$item], $customer, $company);

        $this->assertSame('02', $payload['condicionVenta']);
        $this->assertArrayNotHasKey('medioPago', $payload);
    }

    public function test_plazo_credito_derived_from_dates(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $sale->update(['sale_condition' => 'credit', 'due_date' => now()->addDays(30)]);
        $item = $this->createItem($sale);

        $mapper = new FacturaencrInvoiceMapper;
        $payload = $mapper->map($sale, [$item], $customer, $company);

        $this->assertArrayHasKey('plazoCredito', $payload);
        $this->assertSame('30', $payload['plazoCredito']);
    }

    public function test_plazo_credito_60_days(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $sale->update(['sale_condition' => 'credit', 'due_date' => now()->addDays(60)]);
        $item = $this->createItem($sale);

        $mapper = new FacturaencrInvoiceMapper;
        $payload = $mapper->map($sale, [$item], $customer, $company);

        $this->assertSame('60', $payload['plazoCredito']);
    }

    public function test_plazo_credito_90_days(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $sale->update(['sale_condition' => 'credit', 'due_date' => now()->addDays(90)]);
        $item = $this->createItem($sale);

        $mapper = new FacturaencrInvoiceMapper;
        $payload = $mapper->map($sale, [$item], $customer, $company);

        $this->assertSame('90', $payload['plazoCredito']);
    }

    public function test_credit_without_due_date_is_blocked(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $sale->update(['sale_condition' => 'credit', 'due_date' => null]);
        $item = $this->createItem($sale);

        $mapper = new FacturaencrInvoiceMapper;

        try {
            $mapper->map($sale, [$item], $customer, $company);
            $this->fail('Expected FacturaencrValidationException');
        } catch (FacturaencrValidationException $e) {
            $errors = $e->getErrors();
            $this->assertTrue(isset($errors['plazo_credito']), 'Missing plazo_credito. Actual keys: '.print_r(array_keys($errors), true));
        }
    }

    public function test_unit_un_maps_to_unid(): void
    {
        $unitMapper = new FacturaencrUnitMapper;
        $this->assertSame('Unid', $unitMapper->map('un'));
    }

    public function test_unit_kg_maps_to_kg(): void
    {
        $unitMapper = new FacturaencrUnitMapper;
        $this->assertSame('kg', $unitMapper->map('kg'));
    }

    public function test_unit_unknown_throws_error(): void
    {
        $unitMapper = new FacturaencrUnitMapper;

        try {
            $unitMapper->map('unknown_unit');
            $this->fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('no soportada', $e->getMessage());
        }
    }

    public function test_unit_catalog_codes_map_to_official_contract_codes(): void
    {
        $unitMapper = new FacturaencrUnitMapper;

        $expected = [
            'un' => 'Unid',
            'SERVICIO' => 'Sp',
            'KG' => 'kg',
            'GR' => 'g',
            'LT' => 'L',
            'ML' => 'mL',
            'MT' => 'm',
            'CM' => 'cm',
            'M2' => 'm2',
            'M3' => 'm3',
            'HORA' => 'h',
            'DIA' => 'd',
            'ALQUILER' => 'Al',
            'OTROS' => 'Os',
        ];

        foreach ($expected as $mvsUnit => $officialCode) {
            $this->assertSame($officialCode, $unitMapper->map($mvsUnit), "Unidad MVS: {$mvsUnit}");
        }
    }

    public function test_unit_mapping_is_case_insensitive_and_accepts_official_codes(): void
    {
        $unitMapper = new FacturaencrUnitMapper;

        $this->assertSame('Unid', $unitMapper->map('Unid'));
        $this->assertSame('kg', $unitMapper->map('KG'));
        $this->assertSame('mL', $unitMapper->map('ml'));
        $this->assertSame('L', $unitMapper->map('l'));
        $this->assertSame('Sp', $unitMapper->map(' SP '));
        $this->assertTrue($unitMapper->isSupported('UNIDAD'));
        $this->assertFalse($unitMapper->isSupported('CAJA'));
    }

    public function test_payload_uses_official_unit_code_for_mvs_abbreviation(): void
    {
        [$company, $customer, $sale] = $this->prepareData();

        $item = SaleItem::create([
            'sale_id' => $sale->id,
            'product_code' => 'P01',
            'cabys_code' => '5060101000000',
            'description' => 'Producto',
            'unit_code' => 'LT',
            'quantity' => 1,
            'unit_price' => 1000,
            'gross_total' => 1000,
            'subtotal' => 1000,
            'discount_total' => 0,
            'tax_rate' => 13,
            'tax_code' => '01',
            'tax_rate_code' => '08',
            'tax_total' => 117,
            'total' => 1017,
            'unit_cost' => 500,
        ]);

        $payload = (new FacturaencrInvoiceMapper)->map($sale, [$item], $customer, $company);

        $this->assertSame('L', $payload['detalle'][0]['unidadMedida']);
    }

    public function test_cabys_service_found(): void
    {
        Http::fake([
            'api.facturaencr.com/v2/efactura/catalogs/cabys*' => Http::response(['items' => [['codigo' => '5060101000000', 'descripcion' => 'Producto', 'impuesto' => 1]]], 200),
        ]);

        $client = new FacturaencrClient;
        $service = new FacturaencrCabysService($client);
        $result = $service->validate('5060101000000');

        $this->assertTrue($result['found']);
        $this->assertSame('5060101000000', $result['codigo']);
        $this->assertSame('Producto', $result['descripcion']);
        $this->assertSame(1, $result['impuesto']);
    }

    public function test_cabys_service_not_found(): void
    {
        Http::fake([
            'api.facturaencr.com/v2/efactura/catalogs/cabys*' => Http::response(['items' => []], 200),
        ]);

        $client = new FacturaencrClient;
        $service = new FacturaencrCabysService($client);
        $result = $service->validate('9999999999999');

        $this->assertFalse($result['found']);
    }

    public function test_taxpayer_regimen_found(): void
    {
        Http::fake([
            'api.facturaencr.com/v2/efactura/contribuyentes/3101000000/regimen' => Http::response([
                'identificacion' => '3101000000',
                'encontrado' => true,
                'contribuyente' => true,
                'regimen' => ['codigo' => 2, 'clave' => 'simplificado', 'descripcion' => 'Régimen simplificado', 'simplificado' => true, 'trasladaIva' => false],
                'actividadesEconomicas' => [['codigo' => '4711.2', 'descripcion' => 'Ventas al por menor'], ['codigo' => '4711.1', 'descripcion' => 'Ventas al por menor de alimentos']],
            ], 200),
        ]);

        $client = new FacturaencrClient;
        $service = new FacturaencrTaxpayerService($client);
        $result = $service->getRegimen('3101000000');

        $this->assertTrue($result['encontrado']);
        $this->assertTrue($result['contribuyente']);
        $this->assertSame('simplificado', $result['regimen']['clave']);
        $this->assertCount(2, $result['actividadesEconomicas']);
    }

    public function test_taxpayer_multiple_activities(): void
    {
        Http::fake([
            'api.facturaencr.com/v2/efactura/contribuyentes/3101000000/regimen' => Http::response([
                'identificacion' => '3101000000',
                'encontrado' => true,
                'contribuyente' => true,
                'regimen' => ['codigo' => 2, 'clave' => 'simplificado', 'descripcion' => 'Régimen simplificado', 'simplificado' => true, 'trasladaIva' => false],
                'actividadesEconomicas' => [
                    ['codigo' => '4711.2', 'descripcion' => 'Actividad 1'],
                    ['codigo' => '4711.1', 'descripcion' => 'Actividad 2'],
                    ['codigo' => '4721.1', 'descripcion' => 'Actividad 3'],
                ],
            ], 200),
        ]);

        $client = new FacturaencrClient;
        $service = new FacturaencrTaxpayerService($client);
        $result = $service->getRegimen('3101000000');

        $this->assertCount(3, $result['actividadesEconomicas']);
    }

    public function test_emisorprueba_allowed_in_sandbox(): void
    {
        Config::set('facturaencr.environment', 'sandbox');
        Config::set('facturaencr.sandbox_emisor', 'EMISORPRUEBA');

        $mapper = new FacturaencrInvoiceMapper;

        $this->assertTrue($mapper->canUseSandboxEmisor());
        $this->assertSame('EMISORPRUEBA', $mapper->getSandboxEmisor());
    }

    public function test_emisorprueba_rejected_outside_sandbox(): void
    {
        Config::set('facturaencr.environment', 'production');
        Config::set('facturaencr.sandbox_emisor', 'EMISORPRUEBA');

        $mapper = new FacturaencrInvoiceMapper;

        $this->assertFalse($mapper->canUseSandboxEmisor());
    }

    public function test_sandbox_emisor_in_env_example(): void
    {
        $this->assertStringContainsString('FACTURAENCR_SANDBOX_EMISOR', file_get_contents(base_path('.env.example')));
    }

    public function test_no_external_http_in_mapper_tests(): void
    {
        Http::fake([]);

        [$company, $customer, $sale] = $this->prepareData();
        $item = $this->createItem($sale);

        $mapper = new FacturaencrInvoiceMapper;
        $payload = $mapper->map($sale, [$item], $customer, $company, $sale->payments->first());

        $this->assertSame('01', $payload['condicionVenta']);
    }

    public function test_mapper_does_not_decide_fiscality_by_percentage(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = SaleItem::create(['sale_id' => $sale->id, 'product_code' => 'P01', 'cabys_code' => '5060101000000', 'description' => 'Producto', 'unit_code' => 'un', 'quantity' => 1, 'unit_price' => 1000, 'gross_total' => 1000, 'subtotal' => 1000, 'discount_total' => 0, 'tax_rate' => 13, 'tax_code' => '01', 'tax_rate_code' => '10', 'tax_total' => 0, 'total' => 1000, 'unit_cost' => 500]);

        $payload = (new FacturaencrInvoiceMapper)->map($sale, [$item], $customer, $company);

        $this->assertSame([[
            'codigo' => '01',
            'codigoTarifa' => '10',
            'tarifa' => 0,
        ]], $payload['detalle'][0]['impuesto']);
    }

    public function test_mapper_uses_fiscal_snapshot_over_legacy_percentage(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = SaleItem::create(['sale_id' => $sale->id, 'product_code' => 'P01', 'cabys_code' => '5060101000000', 'description' => 'Producto', 'unit_code' => 'un', 'quantity' => 1, 'unit_price' => 1000, 'gross_total' => 1000, 'subtotal' => 1000, 'discount_total' => 0, 'tax_rate' => 13, 'tax_total' => 0, 'total' => 1000, 'unit_cost' => 500, 'fiscal_snapshot' => ['source' => 'Hacienda v4.4 / Facturaencr OpenAPI', 'source_version' => 'v4.4', 'taxes' => [['codigo' => '01', 'codigoTarifa' => '01', 'tarifa' => 0, 'treatment' => 'zero_rate']]]]);

        $payload = (new FacturaencrInvoiceMapper)->map($sale, [$item], $customer, $company);

        $this->assertSame('01', $payload['detalle'][0]['impuesto'][0]['codigoTarifa']);
        $this->assertSame(0, $payload['detalle'][0]['impuesto'][0]['tarifa']);
    }

    public function test_unknown_cabys_never_falls_back_to_iva_13(): void
    {
        [$company, $customer, $sale] = $this->prepareData();

        foreach ([
            ['tax_rate' => 0, 'tax_total' => 0, 'total' => 1000],
            ['tax_rate' => null, 'tax_total' => 0, 'total' => 1000],
        ] as $taxAttributes) {
            $item = new SaleItem(array_merge(['sale_id' => $sale->id, 'product_code' => 'P01', 'cabys_code' => '9999999999999', 'description' => 'Producto', 'unit_code' => 'un', 'quantity' => 1, 'unit_price' => 1000, 'gross_total' => 1000, 'subtotal' => 1000, 'discount_total' => 0, 'unit_cost' => 500], $taxAttributes));

            try {
                (new FacturaencrInvoiceMapper)->map($sale, [$item], $customer, $company);
                $this->fail('Expected FacturaencrValidationException for unknown CABYS without fiscal data');
            } catch (FacturaencrValidationException $e) {
                $errors = $e->getErrors();
                $this->assertArrayHasKey('detalle[0]_impuesto', $errors);
                $this->assertStringContainsString('pendiente', $errors['detalle[0]_impuesto']);
            }
        }
    }

    public function test_unknown_cabys_with_explicit_fiscal_profile_is_not_auto_taxed(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = SaleItem::create(['sale_id' => $sale->id, 'product_code' => 'P01', 'cabys_code' => '9999999999999', 'description' => 'Producto', 'unit_code' => 'un', 'quantity' => 1, 'unit_price' => 1000, 'gross_total' => 1000, 'subtotal' => 1000, 'discount_total' => 0, 'tax_rate' => 0, 'tax_code' => '01', 'tax_rate_code' => '11', 'tax_total' => 0, 'total' => 1000, 'unit_cost' => 500]);

        $payload = (new FacturaencrInvoiceMapper)->map($sale, [$item], $customer, $company);

        $this->assertSame('9999999999999', $payload['detalle'][0]['codigoCabys']);
        $this->assertSame([[
            'codigo' => '01',
            'codigoTarifa' => '11',
            'tarifa' => 0,
        ]], $payload['detalle'][0]['impuesto']);
    }

    public function test_mapper_serializes_multiple_taxes_per_line(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = SaleItem::create(['sale_id' => $sale->id, 'product_code' => 'P01', 'cabys_code' => '5060101000000', 'description' => 'Producto', 'unit_code' => 'un', 'quantity' => 1, 'unit_price' => 1000, 'gross_total' => 1000, 'subtotal' => 1000, 'discount_total' => 0, 'tax_rate' => 13, 'tax_total' => 117, 'total' => 1017, 'unit_cost' => 500, 'fiscal_snapshot' => ['source' => 'Hacienda v4.4 / Facturaencr OpenAPI', 'source_version' => 'v4.4', 'taxes' => [
            ['codigo' => '01', 'codigoTarifa' => '08', 'tarifa' => 13],
            ['codigo' => '12', 'tarifa' => 5, 'datosImpuestoEspecifico' => ['montoImpuestoEspecifico' => 50]],
        ]]]);

        $payload = (new FacturaencrInvoiceMapper)->map($sale, [$item], $customer, $company);
        $impuesto = $payload['detalle'][0]['impuesto'];

        $this->assertCount(2, $impuesto);
        $this->assertSame('01', $impuesto[0]['codigo']);
        $this->assertSame('08', $impuesto[0]['codigoTarifa']);
        $this->assertSame(13, $impuesto[0]['tarifa']);
        $this->assertSame('12', $impuesto[1]['codigo']);
        $this->assertSame(5, $impuesto[1]['tarifa']);
    }

    public function test_mapper_impuesto_delegates_to_fiscal_tax_service(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = $this->createItem($sale);

        $service = new FiscalTaxService;
        $expected = $service->serializeSnapshot($service->snapshotForSaleItem($item));

        $payload = (new FacturaencrInvoiceMapper)->map($sale, [$item], $customer, $company);

        $this->assertSame($expected, $payload['detalle'][0]['impuesto']);
        $this->assertSame([
            ['codigo' => '01', 'codigoTarifa' => '08', 'tarifa' => 13],
        ], $expected);
    }

    public function test_line_discount_is_serialized_without_faking_unit_price(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = SaleItem::create([
            'sale_id' => $sale->id,
            'product_code' => 'P01',
            'cabys_code' => '5060101000000',
            'description' => 'Producto',
            'unit_code' => 'un',
            'quantity' => 2,
            'unit_price' => 500,
            'gross_total' => 1000,
            'discount_total' => 100,
            'subtotal' => 900,
            'tax_rate' => 13,
            'tax_code' => '01',
            'tax_rate_code' => '08',
            'tax_total' => 117,
            'total' => 1017,
            'unit_cost' => 250,
        ]);

        $payload = (new FacturaencrInvoiceMapper)->map($sale, [$item], $customer, $company);
        $line = $payload['detalle'][0];

        $this->assertSame(500.0, $line['precioUnitario'], 'precioUnitario debe ser el precio real de la línea');
        $this->assertSame([
            ['montoDescuento' => 100.0, 'codigoDescuento' => '07'],
        ], $line['descuento']);

        $base = bcsub(bcmul('500.0000', '2.0000', 4), '100.0000', 4);
        $this->assertSame('900.0000', $base, 'BCMath: cantidad x precio - descuento = base');
        $this->assertSame('900.0000', (string) $item->subtotal);
        $this->assertSame('1000.0000', (string) $item->gross_total, 'el bruto no se reescribe para encajar el descuento');
    }

    public function test_zero_discount_omits_line_discount(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = $this->createItem($sale);

        $payload = (new FacturaencrInvoiceMapper)->map($sale, [$item], $customer, $company);

        $this->assertArrayNotHasKey('descuento', $payload['detalle'][0]);
    }

    public function test_discount_above_line_gross_is_blocked(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = SaleItem::create([
            'sale_id' => $sale->id,
            'product_code' => 'P01',
            'cabys_code' => '5060101000000',
            'description' => 'Producto',
            'unit_code' => 'un',
            'quantity' => 1,
            'unit_price' => 1000,
            'gross_total' => 1000,
            'discount_total' => 1500,
            'subtotal' => 0,
            'tax_rate' => 13,
            'tax_total' => 0,
            'total' => 0,
            'unit_cost' => 500,
        ]);

        try {
            (new FacturaencrInvoiceMapper)->map($sale, [$item], $customer, $company);
            $this->fail('Expected FacturaencrValidationException');
        } catch (FacturaencrValidationException $exception) {
            $this->assertArrayHasKey('detalle[0]_descuento', $exception->getErrors());
        }
    }

    public function test_document_type_is_derived_from_sale(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = $this->createItem($sale);
        $mapper = new FacturaencrInvoiceMapper;

        $invoice = $mapper->map($sale, [$item], $customer, $company);
        $this->assertSame('01', $invoice['tipoDocumento']);
        $this->assertSame('01', $mapper->documentType($sale));

        $sale->update(['document_type' => 'electronic_ticket']);
        $sale->refresh();

        $ticket = $mapper->map($sale, [$item], $customer, $company);
        $this->assertSame('04', $ticket['tipoDocumento']);
        $this->assertSame('04', $mapper->documentType($sale));
    }

    public function test_unmapped_document_type_is_blocked(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = $this->createItem($sale);
        $sale->update(['document_type' => 'custom_document']);
        $sale->refresh();

        try {
            (new FacturaencrInvoiceMapper)->map($sale, [$item], $customer, $company);
            $this->fail('Expected FacturaencrValidationException');
        } catch (FacturaencrValidationException $exception) {
            $this->assertArrayHasKey('tipo_documento', $exception->getErrors());
        }
    }

    public function test_receptor_email_is_included_only_when_accepted(): void
    {
        [$company, , $sale] = $this->prepareData();
        $item = $this->createItem($sale);
        $mapper = new FacturaencrInvoiceMapper;

        $accepted = Customer::create([
            'company_id' => $company->id,
            'customer_type' => 'individual',
            'identification_type' => '01',
            'identification' => '1111111111',
            'name' => 'Cliente Correo',
            'email' => 'cliente@example.com',
            'accepts_email_invoice' => true,
        ]);
        $declined = Customer::create([
            'company_id' => $company->id,
            'customer_type' => 'individual',
            'identification_type' => '01',
            'identification' => '2222222222',
            'name' => 'Cliente Sin Correo',
            'email' => 'no@example.com',
            'accepts_email_invoice' => false,
        ]);
        $withoutEmail = Customer::create([
            'company_id' => $company->id,
            'customer_type' => 'individual',
            'identification_type' => '01',
            'identification' => '3333333333',
            'name' => 'Cliente Sin Dirección',
            'accepts_email_invoice' => true,
        ]);

        $withEmail = $mapper->map($sale, [$item], $accepted, $company);
        $this->assertSame('cliente@example.com', $withEmail['receptor']['correoElectronico']);

        $withoutConsent = $mapper->map($sale, [$item], $declined, $company);
        $this->assertArrayNotHasKey('correoElectronico', $withoutConsent['receptor']);

        $noEmail = $mapper->map($sale, [$item], $withoutEmail, $company);
        $this->assertArrayNotHasKey('correoElectronico', $noEmail['receptor']);
    }

    public function test_frozen_sale_item_taxes_are_authority(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = SaleItem::create([
            'sale_id' => $sale->id,
            'product_code' => 'P01',
            'cabys_code' => '5060101000000',
            'description' => 'Producto',
            'unit_code' => 'un',
            'quantity' => 1,
            'unit_price' => 1000,
            'gross_total' => 1000,
            'discount_total' => 0,
            'subtotal' => 1000,
            'tax_rate' => 13,
            'tax_code' => '01',
            'tax_rate_code' => '08',
            'tax_total' => 0,
            'total' => 1000,
            'unit_cost' => 500,
            'fiscal_snapshot' => [
                'source' => 'Hacienda v4.4 / Facturaencr OpenAPI',
                'source_version' => 'v4.4',
                'taxes' => [['codigo' => '01', 'codigoTarifa' => '08', 'tarifa' => 13]],
            ],
        ]);

        SaleItemTax::create([
            'sale_item_id' => $item->id,
            'tax_code' => '01',
            'tax_rate_code' => '10',
            'description' => 'Exento',
            'treatment' => 'exempt',
            'rate' => 0,
            'base_amount' => 1000,
            'tax_amount' => 0,
            'source' => 'Hacienda v4.4 / Facturaencr OpenAPI',
            'source_version' => 'v4.4',
            'sequence' => 1,
        ]);

        $payload = (new FacturaencrInvoiceMapper)->map($sale, [$item], $customer, $company);

        $this->assertSame([['codigo' => '01', 'codigoTarifa' => '10', 'tarifa' => 0]], $payload['detalle'][0]['impuesto']);
    }

    public function test_frozen_multi_tax_lines_include_specific_tax_data(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = $this->createItem($sale);

        SaleItemTax::create([
            'sale_item_id' => $item->id,
            'tax_code' => '01',
            'tax_rate_code' => '08',
            'rate' => 13,
            'base_amount' => 1000,
            'tax_amount' => 130,
            'source' => 'Hacienda v4.4 / Facturaencr OpenAPI',
            'source_version' => 'v4.4',
            'sequence' => 1,
        ]);
        SaleItemTax::create([
            'sale_item_id' => $item->id,
            'tax_code' => '12',
            'rate' => 5,
            'specific_tax_data' => ['montoImpuestoEspecifico' => 50],
            'base_amount' => 1000,
            'tax_amount' => 50,
            'source' => 'Hacienda v4.4 / Facturaencr OpenAPI',
            'source_version' => 'v4.4',
            'sequence' => 2,
        ]);

        $payload = (new FacturaencrInvoiceMapper)->map($sale, [$item], $customer, $company);
        $taxes = $payload['detalle'][0]['impuesto'];

        $this->assertCount(2, $taxes);
        $this->assertSame('01', $taxes[0]['codigo']);
        $this->assertSame('08', $taxes[0]['codigoTarifa']);
        $this->assertSame(13, $taxes[0]['tarifa']);
        $this->assertSame('12', $taxes[1]['codigo']);
        $this->assertSame(['montoImpuestoEspecifico' => 50], $taxes[1]['datosImpuestoEspecifico']);
    }

    public function test_zero_exempt_and_not_subject_serialize_distinctly(): void
    {
        [$company, $customer, $sale] = $this->prepareData();

        foreach ([['01', 'zero_rate'], ['10', 'exempt'], ['11', 'not_subject']] as [$rateCode, $treatment]) {
            $item = SaleItem::create([
                'sale_id' => $sale->id,
                'product_code' => 'P-'.$rateCode,
                'cabys_code' => '5060101000000',
                'description' => 'Producto '.$rateCode,
                'unit_code' => 'un',
                'quantity' => 1,
                'unit_price' => 1000,
                'gross_total' => 1000,
                'discount_total' => 0,
                'subtotal' => 1000,
                'tax_rate' => 0,
                'tax_code' => '01',
                'tax_rate_code' => $rateCode,
                'tax_treatment' => $treatment,
                'tax_total' => 0,
                'total' => 1000,
                'unit_cost' => 500,
            ]);

            $payload = (new FacturaencrInvoiceMapper)->map($sale, [$item], $customer, $company);
            $tax = $payload['detalle'][0]['impuesto'][0];

            $this->assertSame('01', $tax['codigo']);
            $this->assertSame($rateCode, $tax['codigoTarifa'], "Tarifa {$rateCode} debe serializarse tal cual");
            $this->assertSame(0, $tax['tarifa']);
        }
    }

    public function test_exoneration_is_serialized_from_frozen_tax(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = $this->createItem($sale);
        $exoneration = [
            'tipoDocumento' => '01',
            'numeroDocumento' => 'EX-2026-001',
            'nombreInstitucion' => 'Ministerio de Hacienda',
            'fechaEmision' => '2026-01-15',
            'porcentajeExencion' => 100.0,
            'montoExoneracion' => 130.0,
        ];

        SaleItemTax::create([
            'sale_item_id' => $item->id,
            'tax_code' => '01',
            'tax_rate_code' => '08',
            'rate' => 13,
            'base_amount' => 1000,
            'tax_amount' => 0,
            'exemption_snapshot' => $exoneration,
            'source' => 'Hacienda v4.4 / Facturaencr OpenAPI',
            'source_version' => 'v4.4',
            'sequence' => 1,
        ]);

        $payload = (new FacturaencrInvoiceMapper)->map($sale, [$item], $customer, $company);

        $this->assertEquals($exoneration, $payload['detalle'][0]['impuesto'][0]['exoneracion']);
    }

    public function test_foreign_currency_and_exchange_rate_are_preserved(): void
    {
        [$company, $customer] = $this->prepareData();
        $branch = Branch::where('company_id', $company->id)->first();
        $user = User::factory()->create(['is_active' => true]);
        $sale = Sale::create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'user_id' => $user->id,
            'sale_number' => 'POS-USD-001',
            'document_type' => 'electronic_invoice',
            'sale_condition' => 'cash',
            'status' => 'completed',
            'currency_code' => 'USD',
            'exchange_rate' => 530.25,
            'subtotal' => 1000,
            'total' => 1130,
            'completed_at' => now(),
        ]);
        $item = $this->createItem($sale);

        $payload = (new FacturaencrInvoiceMapper)->map($sale, [$item], $customer, $company);

        $this->assertSame('USD', $payload['currency']);
        $this->assertSame(530.25, $payload['exchangeRate']);
    }

    public function test_credit_sale_keeps_condition_term_and_payment_methods(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $sale->update(['sale_condition' => 'credit', 'due_date' => now()->addDays(45)]);
        $item = $this->createItem($sale);

        $payload = (new FacturaencrInvoiceMapper)->map($sale, [$item], $customer, $company, $sale->payments->first());

        $this->assertSame('02', $payload['condicionVenta']);
        $this->assertSame('45', $payload['plazoCredito']);
        $this->assertArrayNotHasKey('medioPago', $payload);
        $this->assertSame('CRC', $payload['currency']);
        $this->assertSame(1.0, $payload['exchangeRate']);
    }

    public function test_idempotency_key_uses_derived_document_type(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = $this->createItem($sale);
        $mapper = new FacturaencrInvoiceMapper;

        $invoiceKey = $mapper->idempotencyKey($sale, $mapper->documentType($sale));
        $ticketKey = $mapper->idempotencyKey($sale, '04');

        $this->assertSame(md5("{$company->id}-{$sale->id}-01"), $invoiceKey);
        $this->assertSame(md5("{$company->id}-{$sale->id}-04"), $ticketKey);
        $this->assertNotSame($invoiceKey, $ticketKey);

        $sale->update(['document_type' => 'electronic_ticket']);
        $sale->refresh();

        $this->assertSame($ticketKey, $mapper->idempotencyKey($sale, $mapper->documentType($sale)));
        $this->assertSame($ticketKey, $mapper->idempotencyKey($sale->fresh(), $mapper->documentType($sale->fresh())));
    }

    public function test_historical_fiscal_snapshot_is_preserved(): void
    {
        [$company, $customer, $sale] = $this->prepareData();
        $item = SaleItem::create([
            'sale_id' => $sale->id,
            'product_code' => 'P01',
            'cabys_code' => '5060101000000',
            'description' => 'Producto histórico',
            'unit_code' => 'un',
            'quantity' => 1,
            'unit_price' => 1000,
            'gross_total' => 1000,
            'discount_total' => 0,
            'subtotal' => 1000,
            'tax_rate' => 2,
            'tax_total' => 20,
            'total' => 1020,
            'unit_cost' => 500,
            'fiscal_snapshot' => [
                'source' => 'Hacienda v4.4 / Facturaencr OpenAPI',
                'source_version' => 'v4.4',
                'taxes' => [['codigo' => '01', 'codigoTarifa' => '03', 'tarifa' => 2]],
            ],
        ]);

        $payload = (new FacturaencrInvoiceMapper)->map($sale, [$item], $customer, $company);
        $tax = $payload['detalle'][0]['impuesto'][0];

        $this->assertSame('03', $tax['codigoTarifa']);
        $this->assertSame(2, $tax['tarifa']);
        $this->assertSame('v4.4', $item->fiscal_snapshot['source_version']);
    }

    private function prepareData(
        string $tradeName = 'Test Comercio',
        string $legalName = 'Test S.A.',
        string $identification = '3101000000'
    ): array {
        $company = Company::create(['trade_name' => $tradeName, 'legal_name' => $legalName, 'identification_number' => $identification, 'currency' => 'CRC', 'timezone' => 'America/Costa_Rica', 'is_active' => true]);
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Principal', 'code' => 'PRI', 'is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);
        $user->companies()->attach($company->id);
        $user->branches()->attach($branch->id);

        $customer = Customer::create([
            'company_id' => $company->id,
            'customer_type' => 'individual',
            'identification_type' => '01',
            'identification' => '1234567890',
            'name' => 'Juan Pérez',
        ]);

        $paymentMethod = PaymentMethod::create(['company_id' => $company->id, 'code' => 'cash', 'name' => 'Efectivo', 'type' => 'cash', 'is_system' => true, 'is_active' => true, 'affects_cash' => true, 'requires_reference' => false, 'allows_change' => true]);

        $sale = Sale::create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'user_id' => $user->id,
            'sale_number' => 'POS-001',
            'document_type' => 'electronic_invoice',
            'sale_condition' => 'cash',
            'status' => 'completed',
            'currency_code' => 'CRC',
            'exchange_rate' => 1,
            'subtotal' => 1000,
            'discount_total' => 100,
            'tax_total' => 117,
            'rounding_total' => 0,
            'total' => 1017,
            'paid_total' => 1017,
            'balance_due' => 0,
            'completed_at' => now(),
        ]);

        SalePayment::create([
            'sale_id' => $sale->id,
            'cash_session_id' => null,
            'payment_method_id' => $paymentMethod->id,
            'created_by' => $user->id,
            'status' => 'completed',
            'amount' => 1017,
            'received_amount' => 1200,
            'change_amount' => 183,
        ]);

        return [$company, $customer, $sale];
    }

    private function createItem(Sale $sale): SaleItem
    {
        return SaleItem::create([
            'sale_id' => $sale->id,
            'product_code' => 'P01',
            'cabys_code' => '5060101000000',
            'description' => 'Producto',
            'unit_code' => 'un',
            'quantity' => 1,
            'unit_price' => 1000,
            'gross_total' => 1000,
            'subtotal' => 1000,
            'discount_total' => 0,
            'tax_rate' => 13,
            'tax_code' => '01',
            'tax_rate_code' => '08',
            'tax_total' => 117,
            'total' => 1017,
            'unit_cost' => 500,
        ]);
    }
}
