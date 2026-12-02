<?php

use App\Http\Modules\Cortes\Models\Corte;
use App\Http\Modules\Cortes\Models\CorteInvoice;

test('la nota crédito reconoce la factura con o sin prefijo y separadores', function (string $afecta, string $factura) {
    expect(CorteInvoice::sameNumber($afecta, $factura))->toBeTrue();
})->with([
    ['203', 'FE 203'],
    ['FE 203', 'FE 203'],
    ['fe-203', 'FE 203'],
    ['FE203', 'FE 203'],
    [' FE 203 ', '203'],
    ['YM 203', 'FE YM203'],
    ['15102026', 'C-C 15102026'],
]);

test('no confunde números distintos', function (?string $a, ?string $b) {
    expect(CorteInvoice::sameNumber($a, $b))->toBeFalse();
})->with([
    ['203', 'FE 2030'],
    ['20', 'FE 203'],
    ['NC 34', 'FE 34'],
    ['', 'FE 203'],
    [null, 'FE 203'],
]);

test('el corte queda anulado cuando la nota crédito afecta la factura sin el prefijo', function () {
    $corte = new Corte();
    $corte->setRelation('invoices', collect([
        new CorteInvoice(['document_type' => CorteInvoice::TYPE_FACTURA_INICIAL, 'invoice_number' => 'FE 203']),
        new CorteInvoice(['document_type' => CorteInvoice::TYPE_NOTA_CREDITO, 'invoice_number' => 'NC 34', 'related_document' => '203']),
    ]));

    expect($corte->allInvoicesCredited())->toBeTrue();
});
