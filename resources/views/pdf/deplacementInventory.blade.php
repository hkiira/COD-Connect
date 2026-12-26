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
            }
            h1 {
                font-size: 20px;
                text-align: center;
                margin: 0 0 6px 0;
            }
            h2 {
                font-size: 14px;
                margin: 16px 0 6px 0;
                color: #111827;
            }
            .header-box {
                border: 1px solid #d1d5db;
                border-radius: 6px;
                padding: 12px;
                margin-bottom: 14px;
                background: #f9fafb;
                text-align: center;
            }
            .meta {
                font-size: 11px;
                color: #4b5563;
            }
            .table {
                border-collapse: collapse;
                width: 100%;
                margin-bottom: 12px;
            }
            .table th, .table td {
                border: 1px solid #d1d5db;
                padding: 7px 8px;
                font-size: 11px;
                text-align: left;
            }
            .table th {
                background-color: #f3f4f6;
                font-weight: bold;
            }
            .num {
                text-align: right;
            }
        </style>
    </head>
    <body>
        <div class="header-box">
            <h1>Historique du mouvement — Bon N° {{ $code }}</h1>
            @if(!empty($status))
                <div class="meta">Statut : {{ strtoupper($status) }}</div>
            @endif
        </div>

        <h2>Dépôt départ : {{ $fromWarehouse['title'] ?? '—' }}</h2>
        <table class="table">
            <thead>
                <tr>
                    <th style="width: 34%;">Articles</th>
                    <th class="num" style="width: 11%;">Stock avant</th>
                    <th class="num" style="width: 11%;">Stock après</th>
                    <th class="num" style="width: 11%;">Expédié</th>
                    <th class="num" style="width: 11%;">Reçu</th>
                    <th class="num" style="width: 11%;">Endommagé</th>
                    <th class="num" style="width: 11%;">Manquant</th>
                </tr>
            </thead>
            <tbody>
                @forelse($fromWarehouse['products'] ?? [] as $product)
                    <tr>
                        <td>{{ $product['title'] ?? '—' }}</td>
                        <td class="num">{{ $product['before'] ?? '—' }}</td>
                        <td class="num">{{ $product['after'] ?? '—' }}</td>
                        <td class="num">{{ $product['quantity'] ?? 0 }}</td>
                        <td class="num">{{ $product['received'] ?? '—' }}</td>
                        <td class="num">{{ $product['damaged'] ?? 0 }}</td>
                        <td class="num">{{ $product['shortage'] ?? 0 }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" style="text-align:center; color:#6b7280;">Aucun article</td>
                    </tr>
                @endforelse
            </tbody>
        </table>

        <h2>Dépôt arrivé : {{ $toWarehouse['title'] ?? '—' }}</h2>
        <table class="table">
            <thead>
                <tr>
                    <th style="width: 34%;">Articles</th>
                    <th class="num" style="width: 11%;">Stock avant</th>
                    <th class="num" style="width: 11%;">Stock après</th>
                    <th class="num" style="width: 11%;">Expédié</th>
                    <th class="num" style="width: 11%;">Reçu</th>
                    <th class="num" style="width: 11%;">Endommagé</th>
                    <th class="num" style="width: 11%;">Manquant</th>
                </tr>
            </thead>
            <tbody>
                @forelse($toWarehouse['products'] ?? [] as $product)
                    <tr>
                        <td>{{ $product['title'] ?? '—' }}</td>
                        <td class="num">{{ $product['before'] ?? '—' }}</td>
                        <td class="num">{{ $product['after'] ?? '—' }}</td>
                        <td class="num">{{ $product['quantity'] ?? 0 }}</td>
                        <td class="num">{{ $product['received'] ?? '—' }}</td>
                        <td class="num">{{ $product['damaged'] ?? 0 }}</td>
                        <td class="num">{{ $product['shortage'] ?? 0 }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" style="text-align:center; color:#6b7280;">Aucun article</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </body>
</html>
