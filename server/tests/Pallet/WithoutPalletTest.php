<?php

use Fleetbase\Ledger\Http\Controllers\Internal\v1\PalletController;
use Fleetbase\Ledger\Http\Controllers\Internal\v1\SettingController;
use Fleetbase\Ledger\Support\Pallet\Extension;
use Fleetbase\Ledger\Tests\CreditNotes\CreditNoteWorld as World;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
 * Ledger where Pallet is not installed, which is how Ledger's own suite runs unless a test loads the
 * stand-ins (PalletBridgeTest does, in its own process): the bridge registers nothing, its routes
 * are not found, and the console is not offered the Pallet switch.
 */
beforeEach(function () {
    if (Extension::installed()) {
        $this->markTestSkipped('Pallet is installed.');
    }
    World::boot();
});
afterEach(fn () => Extension::installed() || World::tearDown());

test('without Pallet, Ledger registers nothing and its Pallet routes are not found', function () {
    Extension::register();

    expect(class_exists('Fleetbase\Pallet\Support\Extensions', false))->toBeFalse()
        ->and(World::json((new SettingController())->getInvoiceSettings())['hasPallet'])->toBeFalse();

    foreach (['salesOrder', 'invoiceSalesOrder'] as $action) {
        try {
            (new PalletController())->{$action}('any-order');
            $status = null;
        } catch (HttpException $notFound) {
            $status = $notFound->getStatusCode();
        }
        expect($status)->toBe(404);
    }
});
