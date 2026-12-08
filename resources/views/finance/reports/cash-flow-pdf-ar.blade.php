<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <title>{{ __('Cash Flow Report') }}</title>
    <style>
        body {
            font-family: 'xbriyaz', sans-serif;
            font-size: 11px;
            color: #333;
            direction: rtl;
            text-align: right;
        }
        .subtitle { color: #666; margin-bottom: 16px; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 16px; direction: rtl; }
        th, td { border: 1px solid #ddd; padding: 5px 6px; text-align: right; }
        th { background-color: #007bff; color: #fff; }
        .summary-table td { border: none; padding: 6px 0 6px 10px; }
        .summary-table .label { color: #666; }
        .text-success { color: #198754; }
        .text-danger { color: #dc3545; }
        /* Dates read more naturally kept left-to-right even in an RTL table. */
        .ltr-cell { direction: ltr; unicode-bidi: embed; text-align: right; }
    </style>
</head>
<body>
    @include('components.pdf-clinic-header', ['documentTitle' => __('Cash Flow Report')])

    <div class="subtitle">
        {{ __('Period') }}: {{ $dateFrom->format('M d, Y') }} - {{ $dateTo->format('M d, Y') }}
    </div>

    <table class="summary-table">
        <tr>
            <td class="label">{{ __('Total Inflows') }}:</td>
            <td class="text-success"><strong>{{ $currencySymbol }}{{ number_format($cashFlowData['totalInflows'], 2) }}</strong></td>
            <td class="label">{{ __('Total Outflows') }}:</td>
            <td class="text-danger"><strong>{{ $currencySymbol }}{{ number_format($cashFlowData['totalOutflows'], 2) }}</strong></td>
            <td class="label">{{ __('Net Cash Flow') }}:</td>
            <td class="{{ $cashFlowData['netCashFlow'] >= 0 ? 'text-success' : 'text-danger' }}">
                <strong>{{ $currencySymbol }}{{ number_format($cashFlowData['netCashFlow'], 2) }}</strong>
            </td>
        </tr>
    </table>

    <table>
        <thead>
            <tr>
                <th>{{ __('Date') }}</th>
                <th>{{ __('Amount') }}</th>
            </tr>
        </thead>
        <tbody>
            <tr><td colspan="2" style="background:#f1f1f1;"><strong>{{ __('Cash Inflows') }}</strong></td></tr>
            @forelse($cashFlowData['inflows'] as $inflow)
                <tr>
                    <td class="ltr-cell">{{ \Carbon\Carbon::parse($inflow->date)->format('M d, Y') }}</td>
                    <td class="text-success">{{ $currencySymbol }}{{ number_format($inflow->amount, 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="2" style="text-align:center;">{{ __('No inflows for the selected period.') }}</td></tr>
            @endforelse
            <tr><th>{{ __('Total Inflows') }}</th><th>{{ $currencySymbol }}{{ number_format($cashFlowData['totalInflows'], 2) }}</th></tr>

            <tr><td colspan="2" style="background:#f1f1f1;"><strong>{{ __('Cash Outflows') }}</strong></td></tr>
            @forelse($cashFlowData['outflows'] as $outflow)
                <tr>
                    <td class="ltr-cell">{{ \Carbon\Carbon::parse($outflow->date)->format('M d, Y') }}</td>
                    <td class="text-danger">{{ $currencySymbol }}{{ number_format($outflow->amount, 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="2" style="text-align:center;">{{ __('No outflows for the selected period.') }}</td></tr>
            @endforelse
            <tr><th>{{ __('Total Outflows') }}</th><th>{{ $currencySymbol }}{{ number_format($cashFlowData['totalOutflows'], 2) }}</th></tr>
        </tbody>
    </table>

    <div style="color:#999; font-size:10px;">{{ __('Generated on') }} {{ now()->format('M d, Y H:i') }}</div>
</body>
</html>
