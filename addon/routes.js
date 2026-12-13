import buildRoutes from 'ember-engines/routes';
export default buildRoutes(function () {
    // Dashboard
    this.route('home', { path: '/' });

    // Receivables
    this.route('billing', function () {
        this.route('invoice-templates', function () {
            this.route('index', { path: '/' }, function () {
                this.route('new');
                this.route('edit', { path: '/:id/edit' });
            });
        });
        this.route('invoices', function () {
            this.route('index', { path: '/' }, function () {
                this.route('new');
                this.route('edit', { path: '/:id/edit' });
                this.route('details', { path: '/:id' }, function () {
                    this.route('index', { path: '/' });
                    this.route('line-items');
                    this.route('transactions');
                    this.route('virtual', { path: '/:slug' });
                });
            });
        });
    });

    // Payments
    this.route('payments', function () {
        this.route('transactions', function () {
            this.route('index', { path: '/' }, function () {
                this.route('details', { path: '/:id' }, function () {
                    this.route('index', { path: '/' });
                    this.route('virtual', { path: '/:slug' });
                });
            });
        });
        this.route('wallets', function () {
            this.route('index', { path: '/' }, function () {
                this.route('new');
                this.route('edit', { path: '/:id/edit' });
                this.route('details', { path: '/:id' }, function () {
                    this.route('index', { path: '/' });
                    this.route('transactions');
                    this.route('virtual', { path: '/:slug' });
                });
            });
        });
        this.route('driver-cash');
        this.route('cash-desk');
        this.route('gateways', function () {
            this.route('index', { path: '/' });
            this.route('new');
            this.route('edit', { path: '/edit/:id' });
            this.route('details', { path: '/:id' }, function () {
                this.route('index', { path: '/' });
                this.route('setup');
                this.route('diagnostics');
                this.route('webhooks');
                this.route('virtual', { path: '/:slug' });
            });
        });
    });

    // Accounting
    this.route('accounting', function () {
        this.route('accounts', function () {
            this.route('index', { path: '/' }, function () {
                this.route('new');
                this.route('edit', { path: '/:id/edit' });
                this.route('details', { path: '/:id' }, function () {
                    this.route('index', { path: '/' });
                    this.route('ledger');
                    this.route('virtual', { path: '/:slug' });
                });
            });
        });
        this.route('journal', function () {
            this.route('index', { path: '/' }, function () {
                this.route('new');
                this.route('edit', { path: '/:id/edit' });
                this.route('details', { path: '/:id' }, function () {
                    this.route('index', { path: '/' });
                    this.route('virtual', { path: '/:slug' });
                });
            });
        });
        this.route('general-ledger');
    });

    // Reports
    this.route('reports', function () {
        this.route('income-statement');
        this.route('balance-sheet');
        this.route('trial-balance');
        this.route('cash-flow');
        this.route('ar-aging');
        this.route('wallet-summary');
    });

    // Settings
    this.route('settings', function () {
        this.route('invoice');
        this.route('payment');
        this.route('accounting');
        this.route('accounting-sync');
    });

    // Pages other extensions add to the sidebar through the `engine:ledger` registry.
    // Last, and only two dynamic segments: every route above is more specific, so it wins.
    this.route('virtual', { path: '/:section/:slug' });
});
