<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Invoice {{ $number }}</title>
    <style>
        @page { margin: 0; }
        /* DejaVu Sans is the font the PDF writer has with every script and currency sign. */
        body { margin: 0; padding: 48px 52px; color: #0f172a; font-family: "DejaVu Sans", sans-serif; font-size: 11px; line-height: 1.5; }
        table { width: 100%; border-collapse: collapse; }
        td, th { padding: 0; text-align: left; vertical-align: top; }
        .muted, th { color: #64748b; }
        .end { text-align: right; }
        .company { font-size: 14px; font-weight: bold; }
        .title { font-size: 22px; font-weight: bold; line-height: 1.1; }
        .stamp { display: inline-block; margin-top: 6px; padding: 1px 8px; border: 1px solid #0f172a; border-radius: 4px; font-size: 9px; font-weight: bold; text-transform: uppercase; }
        .facts { margin-top: 34px; }
        .facts td { width: 25%; padding-right: 12px; }
        .lines { margin-top: 30px; }
        .lines th { padding: 0 8px 8px 0; border-bottom: 1px solid #cbd5e1; font-size: 9px; text-transform: uppercase; }
        .lines td { padding: 9px 8px 9px 0; border-bottom: 1px solid #e2e8f0; }
        .lines .end { padding-right: 0; padding-left: 12px; white-space: nowrap; }
        .totals { width: 46%; margin-top: 14px; margin-left: 54%; }
        .totals td { padding: 3px 0; }
        .totals .due td { padding-top: 9px; border-top: 1px solid #cbd5e1; font-size: 14px; font-weight: bold; }
        .text { margin-top: 26px; }
    </style>
</head>
<body>
    <table>
        <tr>
            <td class="company">{{ $company }}</td>
            <td class="end">
                <div class="title">{{ $title }}</div>
                <div class="muted">{{ $number }}</div>
                @if ($stamp)<div class="stamp">{{ $stamp }}</div>@endif
            </td>
        </tr>
    </table>

    <table class="facts">
        <tr>
            <td>
                <div class="muted">Bill to</div>
                <strong>{{ $customer['name'] ?? '-' }}</strong>
                @if ($customer['email'])<div>{{ $customer['email'] }}</div>@endif
            </td>
            <td><div class="muted">Issued</div><strong>{{ $issued ?? '-' }}</strong></td>
            <td>@if ($against)<div class="muted">For invoice</div><strong>{{ $against }}</strong>@else<div class="muted">Due</div><strong>{{ $due ?? '-' }}</strong>@endif</td>
            <td>@if ($order)<div class="muted">Order</div><strong>{{ $order }}</strong>@endif</td>
        </tr>
    </table>

    <table class="lines">
        <thead>
            <tr><th>Description</th><th class="end">Qty</th><th class="end">Price</th><th class="end">Tax</th><th class="end">Amount</th></tr>
        </thead>
        <tbody>
            @foreach ($items as $item)
                <tr>
                    <td>{{ $item['description'] }}</td>
                    <td class="end">{{ $item['quantity'] }}</td>
                    <td class="end">{{ $item['price'] }}</td>
                    <td class="end">{{ $item['tax'] ?? '-' }}</td>
                    <td class="end">{{ $item['amount'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="totals">
        <tr><td class="muted">Subtotal</td><td class="end">{{ $subtotal }}</td></tr>
        <tr><td class="muted">{{ $taxLabel }}</td><td class="end">{{ $tax }}</td></tr>
        @if ($paid)<tr><td class="muted">Paid</td><td class="end">-{{ $paid }}</td></tr>@endif
        @if ($credit)<tr><td class="muted">Credited</td><td class="end">-{{ $credit }}</td></tr>@endif
        <tr class="due"><td>{{ $dueLabel }}</td><td class="end">{{ $balance }}</td></tr>
    </table>

    @if ($notes)<div class="text"><div class="muted">Notes</div>{!! nl2br(e($notes)) !!}</div>@endif
    @if ($terms)<div class="text"><div class="muted">Terms</div>{!! nl2br(e($terms)) !!}</div>@endif
</body>
</html>
