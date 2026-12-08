<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <title>{{ __('Profit & Loss Report') }}</title>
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
    </style>
</head>
<body>
    @include('components.pdf-clinic-header', ['documentTitle' => __('Profit & Loss Report')])

    <div class="subtitle">
        {{ __('Period') }}: {{ $dateFrom->format('M d, Y') }} - {{ $dateTo->format('M d, Y') }}
    </div>

    <table class="summary-table">
        <tr>
            <td class="label">{{ __('Total Revenue') }}:</td>
            <td class="text-success"><strong>{{ $currencySymbol }}{{ number_format($profitLossData['revenue']['total'], 2) }}</strong></td>
            <td class="label">{{ __('Total Expenses') }}:</td>
            <td class="text-danger"><strong>{{ $currencySymbol }}{{ number_format($profitLossData['expenses']['total'], 2) }}</strong></td>
        </tr>
        <tr>
            <td class="label">{{ __('Net Profit/Loss') }}:</td>
            <td class="{{ $profitLossData['grossProfit'] >= 0 ? 'text-success' : 'text-danger' }}">
                <strong>{{ $currencySymbol }}{{ number_format($profitLossData['grossProfit'], 2) }}</strong>
            </td>
            <td class="label">{{ __('Profit Margin') }}:</td>
            <td><strong>{{ number_format($profitLossData['profitMargin'], 1) }}%</strong></td>
        </tr>
    </table>

    <table>
        <thead>
            <tr>
                <th>{{ __('Service Type') }}</th>
                <th>{{ __('Amount') }}</th>
                <th>{{ __('%') }}</th>
            </tr>
        </thead>
        <tbody>
            <tr><td colspan="3" style="background:#f1f1f1;"><strong>{{ __('Revenue Breakdown') }}</strong></td></tr>
            @forelse($profitLossData['revenue']['byType'] as $type => $amount)
                @php
                    $percentage = $profitLossData['revenue']['total'] > 0
                        ? ($amount / $profitLossData['revenue']['total']) * 100
                        : 0;
                @endphp
                <tr>
                    <td>{{ ucfirst(str_replace('_', ' ', $type)) }}</td>
                    <td class="text-success">{{ $currencySymbol }}{{ number_format($amount, 2) }}</td>
                    <td>{{ number_format($percentage, 1) }}%</td>
                </tr>
            @empty
                <tr><td colspan="3" style="text-align:center;">{{ __('No revenue data found for the selected period.') }}</td></tr>
            @endforelse
            <tr><th>{{ __('Total Revenue') }}</th><th>{{ $currencySymbol }}{{ number_format($profitLossData['revenue']['total'], 2) }}</th><th>100%</th></tr>

            <tr><td colspan="3" style="background:#f1f1f1;"><strong>{{ __('Expense Breakdown') }}</strong></td></tr>
            @forelse($profitLossData['expenses']['byCategory'] as $category => $amount)
                @php
                    $percentage = $profitLossData['expenses']['total'] > 0
                        ? ($amount / $profitLossData['expenses']['total']) * 100
                        : 0;
                @endphp
                <tr>
                    <td>{{ ucfirst(str_replace('_', ' ', $category)) }}</td>
                    <td class="text-danger">{{ $currencySymbol }}{{ number_format($amount, 2) }}</td>
                    <td>{{ number_format($percentage, 1) }}%</td>
                </tr>
            @empty
                <tr><td colspan="3" style="text-align:center;">{{ __('No expense data found for the selected period.') }}</td></tr>
            @endforelse
            <tr><th>{{ __('Total Expenses') }}</th><th>{{ $currencySymbol }}{{ number_format($profitLossData['expenses']['total'], 2) }}</th><th>100%</th></tr>
        </tbody>
    </table>

    <div style="color:#999; font-size:10px;">{{ __('Generated on') }} {{ now()->format('M d, Y H:i') }}</div>
</body>
</html>
