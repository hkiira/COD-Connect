<html>
    <head>
        <style>
            @page {
                margin: 0.8cm 0.8cm;
            }
            body {
                font-family: Arial, sans-serif;
                color: #1f2937;
                font-size: 12px;
                margin: 0;
                padding: 0;
            }
            .header {
                border-bottom: 2px solid #111827;
                padding-bottom: 12px;
                margin-bottom: 18px;
            }
            .header h2 {
                margin: 0 0 4px 0;
                font-size: 22px;
            }
            .header p {
                margin: 2px 0;
                font-size: 12px;
                color: #4b5563;
            }
            .status-badge {
                display: inline-block;
                padding: 3px 8px;
                border-radius: 4px;
                background: #e5e7eb;
                font-size: 11px;
                font-weight: bold;
                text-transform: uppercase;
            }
            .warehouses {
                width: 100%;
                margin-bottom: 18px;
                border-collapse: separate;
                border-spacing: 10px 0;
            }
            .wh-box {
                width: 50%;
                border: 1px solid #d1d5db;
                border-radius: 6px;
                padding: 10px;
                vertical-align: top;
                background: #f9fafb;
            }
            .wh-label {
                font-size: 10px;
                text-transform: uppercase;
                color: #6b7280;
                margin-bottom: 4px;
            }
            .wh-name {
                font-size: 15px;
                font-weight: bold;
                color: #111827;
            }
            table.items {
                width: 100%;
                border-collapse: collapse;
                margin-top: 8px;
            }
            table.items th, table.items td {
                border: 1px solid #d1d5db;
                padding: 7px 8px;
                text-align: left;
                font-size: 11px;
            }
            table.items th {
                background: #f3f4f6;
                font-weight: bold;
            }
            .num {
                text-align: right;
            }
            .summary {
                margin-top: 14px;
                text-align: right;
                font-size: 12px;
            }
            .notes {
                margin-top: 14px;
                padding: 8px 10px;
                border: 1px solid #e5e7eb;
                background: #f9fafb;
                font-size: 11px;
            }
        </style>
    </head>
    <body>
        <div class="header">
            <h2>Bon de Transfert : {{ $code }}</h2>
            <p>
                Par : {{ $user ?? 'Système' }}
                @if(!empty($status))
                    &nbsp;|&nbsp; <span class="status-badge">{{ $status }}</span>
                @endif
            </p>
            @if(!empty($dispatchedAt))
                <p>Expédié le : {{ $dispatchedAt }}</p>
            @endif
            @if(!empty($receivedAt))
                <p>Réceptionné le : {{ $receivedAt }}</p>
            @endif
        </div>

        <table class="warehouses">
            <tr>
                <td class="wh-box">
                    <div class="wh-label">Entrepôt source</div>
                    <div class="wh-name">{{ $fromWarehouse }}</div>
                </td>
                <td class="wh-box">
                    <div class="wh-label">Entrepôt destination</div>
                    <div class="wh-name">{{ $toWarehouse }}</div>
                </td>
            </tr>
        </table>

        <table class="items">
            <thead>
                <tr>
                    <th style="width: 6%;">N°</th>
                    <th style="width: 38%;">Article / Variation</th>
                    <th class="num" style="width: 11%;">Expédié</th>
                    <th class="num" style="width: 11%;">Reçu</th>
                    <th class="num" style="width: 11%;">Endommagé</th>
                    <th class="num" style="width: 11%;">Manquant</th>
                    <th class="num" style="width: 12%;">Prix unit.</th>
                </tr>
            </thead>
            <tbody>
                @forelse($products as $index => $product)
                    <tr>
                        <td>{{ $index + 1 }}</td>
                        <td>
                            {{ $product['title'] }}
                            @if(!empty($product['discrepancy_reason']))
                                <br><small style="color:#6b7280;">Motif : {{ $product['discrepancy_reason'] }}</small>
                            @endif
                        </td>
                        <td class="num">{{ $product['quantity'] }}</td>
                        <td class="num">{{ $product['received_quantity'] ?? '—' }}</td>
                        <td class="num">{{ $product['damaged_quantity'] ?? 0 }}</td>
                        <td class="num">{{ $product['shortage_quantity'] ?? 0 }}</td>
                        <td class="num">{{ number_format((float) ($product['price'] ?? 0), 2, '.', ' ') }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" style="text-align:center; color:#6b7280;">Aucun article</td>
                    </tr>
                @endforelse
            </tbody>
        </table>

        <div class="summary">
            <strong>Total expédié :</strong> {{ $totalQuantity ?? 0 }} unités
            @if(isset($totalReceived) && $totalReceived !== null)
                &nbsp;|&nbsp; <strong>Reçu :</strong> {{ $totalReceived }}
                &nbsp;|&nbsp; <strong>Endommagé :</strong> {{ $totalDamaged ?? 0 }}
                &nbsp;|&nbsp; <strong>Manquant :</strong> {{ $totalShortage ?? 0 }}
            @endif
            &nbsp;|&nbsp; <strong>Valeur totale :</strong> {{ number_format((float) ($total ?? 0), 2, '.', ' ') }}
        </div>

        @if(!empty($description))
            <div class="notes">
                <strong>Notes :</strong> {{ $description }}
            </div>
        @endif
    </body>
</html>
