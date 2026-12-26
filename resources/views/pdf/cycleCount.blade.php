<html>
    <head>
        <style>
            @page {
                margin: 0.8cm 0.8cm;
            }
            body {
                font-family: Arial, sans-serif;
                color: #1f2937;
                font-size: 11px;
                margin: 0;
                padding: 0;
            }
            .header {
                border-bottom: 2px solid #111827;
                padding-bottom: 10px;
                margin-bottom: 14px;
            }
            .header h1 {
                margin: 0 0 4px 0;
                font-size: 20px;
            }
            .meta {
                font-size: 11px;
                color: #4b5563;
            }
            .kpi-table {
                width: 100%;
                border-collapse: separate;
                border-spacing: 6px 0;
                margin-bottom: 14px;
            }
            .kpi {
                border: 1px solid #d1d5db;
                border-radius: 6px;
                padding: 8px;
                text-align: center;
                background: #f9fafb;
            }
            .kpi-label {
                font-size: 9px;
                text-transform: uppercase;
                color: #6b7280;
            }
            .kpi-val {
                font-size: 14px;
                font-weight: bold;
                color: #111827;
                margin-top: 2px;
            }
            table.lines {
                width: 100%;
                border-collapse: collapse;
            }
            table.lines th, table.lines td {
                border: 1px solid #d1d5db;
                padding: 6px 7px;
                font-size: 10px;
                text-align: left;
            }
            table.lines th {
                background: #f3f4f6;
                font-weight: bold;
            }
            .num {
                text-align: right;
            }
            .pos {
                color: #047857;
                font-weight: bold;
            }
            .neg {
                color: #b91c1c;
                font-weight: bold;
            }
            .notes {
                margin-top: 12px;
                padding: 8px;
                border: 1px solid #e5e7eb;
                background: #f9fafb;
                font-size: 10px;
            }
        </style>
    </head>
    <body>
        <div class="header">
            <h1>Inventaire Tournant : {{ $session['code'] }}</h1>
            <div class="meta">
                Entrepôt : <strong>{{ $session['warehouse_title'] }}</strong>
                ({{ $session['operational_warehouse_title'] }})
                &nbsp;|&nbsp; Périmètre : <strong>{{ strtoupper($session['scope_type']) }}</strong>
                &nbsp;|&nbsp; Statut : <strong>{{ strtoupper($session['status']) }}</strong>
            </div>
            <div class="meta">
                Démarré par : {{ $session['started_by']['name'] ?? 'Système' }}
                @if(!empty($session['started_at'])) ({{ $session['started_at'] }}) @endif
                @if(!empty($session['approved_by']['name']))
                    &nbsp;|&nbsp; Validé par : {{ $session['approved_by']['name'] }}
                    @if(!empty($session['approved_at'])) ({{ $session['approved_at'] }}) @endif
                @endif
            </div>
        </div>

        @php
            $summary = $session['summary'] ?? [];
        @endphp

        <table class="kpi-table">
            <tr>
                <td class="kpi">
                    <div class="kpi-label">Articles</div>
                    <div class="kpi-val">{{ $summary['total_items'] ?? 0 }}</div>
                </td>
                <td class="kpi">
                    <div class="kpi-label">Comptés</div>
                    <div class="kpi-val">{{ $summary['counted_items'] ?? 0 }}</div>
                </td>
                <td class="kpi">
                    <div class="kpi-label">Écarts</div>
                    <div class="kpi-val">{{ $summary['variance_items'] ?? 0 }}</div>
                </td>
                <td class="kpi">
                    <div class="kpi-label">Écart net (qté)</div>
                    <div class="kpi-val">{{ $summary['net_variance_qty'] ?? 0 }}</div>
                </td>
                <td class="kpi">
                    <div class="kpi-label">Valeur écart</div>
                    <div class="kpi-val">{{ number_format((float) ($summary['variance_value'] ?? 0), 2, '.', ' ') }}</div>
                </td>
            </tr>
        </table>

        <table class="lines">
            <thead>
                <tr>
                    <th style="width: 30%;">Article / Variation</th>
                    <th style="width: 14%;">SKU / Code-barres</th>
                    <th class="num" style="width: 9%;">Attendu</th>
                    <th class="num" style="width: 9%;">Compté</th>
                    <th class="num" style="width: 9%;">Écart</th>
                    <th class="num" style="width: 10%;">Coût unit.</th>
                    <th class="num" style="width: 10%;">Val. écart</th>
                    <th style="width: 9%;">Motif</th>
                </tr>
            </thead>
            <tbody>
                @forelse($session['lines'] ?? [] as $line)
                    @php
                        $varQty = $line['variance_quantity'];
                        $varClass = $varQty !== null ? ($varQty > 0 ? 'pos' : ($varQty < 0 ? 'neg' : '')) : '';
                    @endphp
                    <tr>
                        <td>
                            <strong>{{ $line['product_title'] }}</strong><br>
                            <small style="color:#6b7280;">{{ $line['variation'] }}</small>
                        </td>
                        <td>
                            {{ $line['pva_code'] ?? '—' }}
                            @if(!empty($line['barcode']))
                                <br><small style="color:#6b7280;">{{ $line['barcode'] }}</small>
                            @endif
                        </td>
                        <td class="num">{{ $line['expected_quantity'] }}</td>
                        <td class="num">{{ $line['counted_quantity'] !== null ? $line['counted_quantity'] : '—' }}</td>
                        <td class="num {{ $varClass }}">{{ $varQty !== null ? ($varQty > 0 ? '+' . $varQty : $varQty) : '—' }}</td>
                        <td class="num">{{ number_format((float) ($line['unit_cost'] ?? 0), 2, '.', ' ') }}</td>
                        <td class="num {{ $varClass }}">{{ $line['variance_value'] !== null ? number_format((float) $line['variance_value'], 2, '.', ' ') : '—' }}</td>
                        <td>{{ $line['reason'] ?? '' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" style="text-align:center; color:#6b7280;">Aucune ligne</td>
                    </tr>
                @endforelse
            </tbody>
        </table>

        @if(!empty($session['notes']))
            <div class="notes">
                <strong>Notes :</strong> {{ $session['notes'] }}
            </div>
        @endif
    </body>
</html>
