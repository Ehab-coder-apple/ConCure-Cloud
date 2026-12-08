<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <title>{{ __('Per User Financial Report') }}</title>
    <style>
        body {
            font-family: 'xbriyaz', sans-serif;
            font-size: 10px;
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
        .text-info { color: #0dcaf0; }
    </style>
</head>
<body>
    @include('components.pdf-clinic-header', ['documentTitle' => __('Per User Financial Report')])

    <div class="subtitle">
        {{ __('Period') }}: {{ $dateFrom->format('M d, Y') }} - {{ $dateTo->format('M d, Y') }}
    </div>

    <table class="summary-table">
        <tr>
            <td class="label">{{ __('People') }}:</td><td><strong>{{ $reportData['summary']['people_count'] }}</strong></td>
            <td class="label">{{ __('Billed') }}:</td><td class="text-success">{{ $currencySymbol }}{{ number_format($reportData['summary']['billed_revenue'], 2) }}</td>
            <td class="label">{{ __('Collected') }}:</td><td class="text-info">{{ $currencySymbol }}{{ number_format($reportData['summary']['collected_payments'], 2) }}</td>
            <td class="label">{{ __('Receipts') }}:</td><td>{{ $currencySymbol }}{{ number_format($reportData['summary']['other_receipts'], 2) }}</td>
        </tr>
        <tr>
            <td class="label">{{ __('Expenses') }}:</td><td class="text-danger">{{ $currencySymbol }}{{ number_format($reportData['summary']['expenses'], 2) }}</td>
            <td class="label">{{ __('Net') }}:</td>
            <td class="{{ $reportData['summary']['net_total'] >= 0 ? 'text-success' : 'text-danger' }}">
                <strong>{{ $currencySymbol }}{{ number_format($reportData['summary']['net_total'], 2) }}</strong>
            </td>
        </tr>
    </table>

    <table>
        <thead>
            <tr>
                <th>{{ __('User') }}</th>
                <th>{{ __('Modules') }}</th>
                <th>{{ __('Billed') }}</th>
                <th>{{ __('Collected') }}</th>
                <th>{{ __('Receipts') }}</th>
                <th>{{ __('Total Revenue') }}</th>
                <th>{{ __('Expenses') }}</th>
                <th>{{ __('Net') }}</th>
                <th>{{ __('Activity') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse($reportData['rows'] as $row)
                <tr>
                    <td>{{ $row['user_name'] }} ({{ str_replace('_', ' ', $row['role']) }})</td>
                    <td>{{ collect($row['modules'])->pluck('label')->implode(', ') }}</td>
                    <td class="text-success">{{ $currencySymbol }}{{ number_format($row['billed_revenue'], 2) }}</td>
                    <td class="text-info">{{ $currencySymbol }}{{ number_format($row['collected_payments'], 2) }}</td>
                    <td>{{ $currencySymbol }}{{ number_format($row['other_receipts'], 2) }}</td>
                    <td>{{ $currencySymbol }}{{ number_format($row['total_revenue'], 2) }}</td>
                    <td class="text-danger">{{ $currencySymbol }}{{ number_format($row['expenses'], 2) }}</td>
                    <td class="{{ $row['net_total'] >= 0 ? 'text-success' : 'text-danger' }}">{{ $currencySymbol }}{{ number_format($row['net_total'], 2) }}</td>
                    <td>{{ __('Invoices') }}: {{ $row['invoice_count'] }}, {{ __('Receipts') }}: {{ $row['receipt_count'] }}, {{ __('Expenses') }}: {{ $row['expense_count'] }}</td>
                </tr>
            @empty
                <tr><td colspan="9" style="text-align:center;">{{ __('No financial activity found for the selected filters.') }}</td></tr>
            @endforelse
        </tbody>
    </table>

    <div style="color:#999; font-size:10px;">{{ __('Generated on') }} {{ now()->format('M d, Y H:i') }}</div>
</body>
</html>
