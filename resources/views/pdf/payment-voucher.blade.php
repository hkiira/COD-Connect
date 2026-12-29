<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>{{ $voucher_title }} - {{ $payment['code'] ?? '' }}</title>
    <style>
        @page {
            margin: 1cm 1cm;
        }
        body {
            font-family: 'DejaVu Sans', sans-serif;
            color: #1f2937;
            font-size: 10px;
            line-height: 1.4;
            margin: 0;
            padding: 0;
        }
        table {
            width: 100%;
            border-collapse: collapse;
        }
        .header-table {
            border-bottom: 2px solid #111827;
            margin-bottom: 14px;
            padding-bottom: 10px;
        }
        .header-table td {
            vertical-align: top;
            padding-bottom: 10px;
        }
        .account-name {
            font-size: 14px;
            font-weight: bold;
            color: #111827;
        }
        .account-code {
            font-size: 9px;
            color: #6b7280;
            margin-top: 2px;
        }
        .voucher-title {
            font-size: 16px;
            font-weight: bold;
            color: #111827;
            text-align: right;
            margin: 0;
        }
        .voucher-code {
            font-size: 10px;
            color: #374151;
            text-align: right;
            margin-top: 2px;
        }
        .status-badge {
            display: inline-block;
            padding: 2px 8px;
            font-size: 9px;
            font-weight: bold;
            border: 1px solid #374151;
            border-radius: 3px;
            background: #f3f4f6;
            color: #111827;
            text-transform: uppercase;
            margin-top: 4px;
        }
        .status-paid {
            background: #ecfdf5;
            border-color: #059669;
            color: #047857;
        }
        .status-partial {
            background: #fffbeb;
            border-color: #d97706;
            color: #b45309;
        }
        .status-cancelled {
            background: #fef2f2;
            border-color: #dc2626;
            color: #b91c1c;
        }
        .meta-box {
            border: 1px solid #d1d5db;
            background: #f9fafb;
            padding: 8px 10px;
            margin-bottom: 12px;
        }
        .meta-box td {
            vertical-align: top;
            padding: 2px 6px;
            font-size: 9.5px;
        }
        .meta-label {
            color: #6b7280;
            font-size: 8.5px;
            text-transform: uppercase;
            font-weight: bold;
        }
        .meta-value {
            color: #111827;
            font-size: 10px;
            font-weight: bold;
            margin-top: 1px;
        }
        .kpi-table {
            border-collapse: separate;
            border-spacing: 6px 0;
            margin: 0 -6px 14px -6px;
            width: 100%;
        }
        .kpi-cell {
            width: 33.33%;
            border: 1px solid #d1d5db;
            background: #f9fafb;
            padding: 8px 10px;
            text-align: center;
        }
        .kpi-cell-paid {
            border-color: #a7f3d0;
            background: #ecfdf5;
        }
        .kpi-cell-remaining {
            border-color: #fde68a;
            background: #fffbeb;
        }
        .kpi-label {
            font-size: 8.5px;
            text-transform: uppercase;
            color: #6b7280;
            font-weight: bold;
        }
        .kpi-value {
            font-size: 13px;
            font-weight: bold;
            color: #111827;
            margin-top: 3px;
        }
        .kpi-value-paid {
            color: #047857;
        }
        .kpi-value-remaining {
            color: #b45309;
        }
        .section-title {
            font-size: 11px;
            font-weight: bold;
            color: #111827;
            border-bottom: 1px solid #d1d5db;
            padding-bottom: 4px;
            margin: 14px 0 6px 0;
            text-transform: uppercase;
        }
        table.data-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 10px;
        }
        table.data-table th,
        table.data-table td {
            border: 1px solid #d1d5db;
            padding: 5px 6px;
            font-size: 9px;
            text-align: left;
            vertical-align: top;
        }
        table.data-table th {
            background: #f3f4f6;
            color: #374151;
            font-weight: bold;
            text-transform: uppercase;
            font-size: 8.5px;
        }
        .num {
            text-align: right;
            white-space: nowrap;
        }
        .neg-row td {
            background: #fef2f2;
        }
        .neg-val {
            color: #b91c1c;
            font-weight: bold;
        }
        .pos-val {
            color: #047857;
            font-weight: bold;
        }
        .muted {
            color: #6b7280;
            font-size: 8.5px;
        }
        .tag {
            display: inline-block;
            padding: 1px 5px;
            font-size: 8px;
            border-radius: 2px;
            background: #e5e7eb;
            color: #374151;
            text-transform: uppercase;
        }
        .tag-deduction {
            background: #fee2e2;
            color: #b91c1c;
        }
        .tag-reversed {
            background: #fee2e2;
            color: #b91c1c;
        }
        .tag-legacy {
            background: #dbeafe;
            color: #1d4ed8;
        }
        .notes-box {
            border: 1px solid #e5e7eb;
            background: #f9fafb;
            padding: 8px 10px;
            margin-top: 10px;
            font-size: 9px;
        }
        .signature-table {
            margin-top: 28px;
            width: 100%;
            border-collapse: separate;
            border-spacing: 20px 0;
        }
        .signature-box {
            width: 50%;
            border-top: 1px solid #6b7280;
            padding-top: 6px;
            font-size: 9px;
            color: #374151;
            text-align: center;
        }
        .signature-space {
            height: 44px;
        }
        .footer {
            margin-top: 20px;
            border-top: 1px solid #e5e7eb;
            padding-top: 6px;
            font-size: 8px;
            color: #6b7280;
            text-align: center;
        }
    </style>
</head>
<body>
    @php
        $statusCode = (int) ($payment['statut'] ?? 0);
        $statusClass = match ($statusCode) {
            2 => 'status-paid',
            3 => 'status-partial',
            4 => 'status-cancelled',
            default => '',
        };
        $totalAmount = (float) ($payment['total_amount'] ?? 0);
        $paidAmount = (float) ($payment['paid_amount'] ?? 0);
        $remainingAmount = (float) ($payment['remaining_amount'] ?? 0);
    @endphp

    <table class="header-table">
        <tr>
            <td style="width: 52%;">
                <div class="account-name">{{ $account['name'] ?: 'COD Connect' }}</div>
                @if(!empty($account['code']))
                    <div class="account-code">Code compte : {{ $account['code'] }}</div>
                @endif
                <div class="account-code">Généré le : {{ $generated_at }}</div>
                @if(!empty($generated_by))
                    <div class="account-code">Par : {{ $generated_by }}</div>
                @endif
            </td>
            <td style="width: 48%; text-align: right;">
                <div class="voucher-title">{{ $voucher_title }}</div>
                <div class="voucher-code">Réf. : <strong>{{ $payment['code'] ?? '-' }}</strong></div>
                @if(!empty($payment['batch_code']))
                    <div class="voucher-code">Lot : {{ $payment['batch_code'] }}</div>
                @endif
                <div class="status-badge {{ $statusClass }}">{{ $status_label }}</div>
            </td>
        </tr>
    </table>

    <div class="meta-box">
        <table>
            <tr>
                <td style="width: 45%;">
                    <div class="meta-label">Bénéficiaire</div>
                    <div class="meta-value">{{ $payee_name ?: '-' }}</div>
                    @if(!empty($payment['payment_type']))
                        <div class="muted">Type : {{ ucfirst((string) $payment['payment_type']) }}</div>
                    @endif
                </td>
                <td style="width: 30%;">
                    <div class="meta-label">Période</div>
                    <div class="meta-value">
                        {{ $payment['date_debut'] ?? '-' }}
                        @if(!empty($payment['date_end']) && $payment['date_end'] !== ($payment['date_debut'] ?? null))
                            &rarr; {{ $payment['date_end'] }}
                        @endif
                    </div>
                </td>
                <td style="width: 25%;">
                    <div class="meta-label">Date d'émission</div>
                    <div class="meta-value">{{ $payment['created_at'] ? substr((string) $payment['created_at'], 0, 10) : '-' }}</div>
                </td>
            </tr>
        </table>
    </div>

    <table class="kpi-table">
        <tr>
            <td class="kpi-cell">
                <div class="kpi-label">Montant Total</div>
                <div class="kpi-value">{{ number_format($totalAmount, 2, '.', ' ') }} MAD</div>
            </td>
            <td class="kpi-cell kpi-cell-paid">
                <div class="kpi-label">Total Réglé</div>
                <div class="kpi-value kpi-value-paid">{{ number_format($paidAmount, 2, '.', ' ') }} MAD</div>
            </td>
            <td class="kpi-cell kpi-cell-remaining">
                <div class="kpi-label">Reste à Payer</div>
                <div class="kpi-value kpi-value-remaining">{{ number_format($remainingAmount, 2, '.', ' ') }} MAD</div>
            </td>
        </tr>
    </table>

    @if(!empty($payment['commission_calculation']))
        @php
            $calc = $payment['commission_calculation'];
        @endphp
        <div class="meta-box" style="margin-bottom: 10px;">
            <table>
                <tr>
                    <td style="width: 33%;">
                        <div class="meta-label">Base commission</div>
                        <div class="meta-value">{{ ($calc['basis'] ?? '') === 'delivered' ? 'Commandes livrées' : 'Commandes confirmées' }}</div>
                    </td>
                    <td style="width: 33%;">
                        <div class="meta-label">Tarif unitaire</div>
                        <div class="meta-value">{{ number_format((float) ($calc['rate'] ?? 0), 2, '.', ' ') }} MAD</div>
                    </td>
                    <td style="width: 34%;">
                        <div class="meta-label">Période de calcul</div>
                        <div class="meta-value">{{ $calc['from'] ?? '-' }} &rarr; {{ $calc['to'] ?? '-' }}</div>
                    </td>
                </tr>
            </table>
        </div>
    @endif

    <div class="section-title">Détail des lignes ({{ count($lines) }})</div>
    <table class="data-table">
        <thead>
            <tr>
                <th style="width: 16%;">Type</th>
                <th style="width: 44%;">Description / Référence</th>
                <th class="num" style="width: 20%;">Base</th>
                <th class="num" style="width: 20%;">Montant</th>
            </tr>
        </thead>
        <tbody>
            @forelse($lines as $line)
                @php
                    $lineAmount = (float) ($line['line_amount'] ?? $line['commission'] ?? 0);
                    $isNegative = $lineAmount < 0 || ($line['line_type'] ?? '') === 'deduction';
                @endphp
                <tr class="{{ $isNegative ? 'neg-row' : '' }}">
                    <td>
                        <span class="tag {{ $isNegative ? 'tag-deduction' : '' }}">
                            {{ $line['line_type_label'] ?? $line['line_type'] ?? 'ligne' }}
                        </span>
                    </td>
                    <td>
                        <div><strong>{{ $line['label'] ?? '-' }}</strong></div>
                        @if(!empty($line['order']['code']))
                            <div class="muted">
                                Commande : {{ $line['order']['code'] }}
                                @if(!empty($line['order']['eligible_at']))
                                    | Éligible : {{ substr((string) $line['order']['eligible_at'], 0, 16) }}
                                @endif
                            </div>
                        @endif
                        @if(!empty($line['expense_code']) || !empty($line['expense_type']) || !empty($line['expense_date']))
                            <div class="muted">
                                @if(!empty($line['expense_code'])) Charge : {{ $line['expense_code'] }} @endif
                                @if(!empty($line['expense_type'])) | {{ $line['expense_type'] }} @endif
                                @if(!empty($line['expense_date'])) | {{ $line['expense_date'] }} @endif
                            </div>
                        @endif
                    </td>
                    <td class="num">{{ number_format((float) ($line['amount'] ?? 0), 2, '.', ' ') }} MAD</td>
                    <td class="num {{ $isNegative ? 'neg-val' : '' }}">{{ number_format($lineAmount, 2, '.', ' ') }} MAD</td>
                </tr>
            @empty
                <tr>
                    <td colspan="4" style="text-align: center;" class="muted">Aucune ligne enregistrée.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <div class="section-title">Règlements ({{ count($settlements) }})</div>
    <table class="data-table">
        <thead>
            <tr>
                <th style="width: 20%;">Code</th>
                <th style="width: 14%;">Date</th>
                <th style="width: 18%;">Méthode</th>
                <th style="width: 22%;">Référence</th>
                <th style="width: 12%;">Statut</th>
                <th class="num" style="width: 14%;">Montant</th>
            </tr>
        </thead>
        <tbody>
            @forelse($settlements as $settlement)
                @php
                    $isReversed = !empty($settlement['reversed']);
                    $isLegacy = !empty($settlement['is_legacy_carryover']);
                @endphp
                <tr class="{{ $isReversed ? 'neg-row' : '' }}">
                    <td>{{ $settlement['code'] ?? '-' }}</td>
                    <td>{{ !empty($settlement['created_at']) ? substr((string) $settlement['created_at'], 0, 10) : '-' }}</td>
                    <td>{{ $settlement['payment_method_title'] ?? '-' }}</td>
                    <td>
                        {{ $settlement['reference'] ?? '-' }}
                        @if($isLegacy)
                            <br><span class="tag tag-legacy">Reprise historique</span>
                        @endif
                    </td>
                    <td>
                        @if($isReversed)
                            <span class="tag tag-reversed">Annulé</span>
                        @else
                            <span class="tag">Actif</span>
                        @endif
                    </td>
                    <td class="num {{ $isReversed ? 'neg-val' : 'pos-val' }}">
                        {{ number_format((float) ($settlement['amount'] ?? 0), 2, '.', ' ') }} MAD
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="6" style="text-align: center;" class="muted">Aucun règlement enregistré.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    @if(!empty($payment['description']))
        <div class="notes-box">
            <strong>Notes :</strong> {{ $payment['description'] }}
        </div>
    @endif

    <table class="signature-table">
        <tr>
            <td>
                <div class="signature-space"></div>
                <div class="signature-box">Service Finance</div>
            </td>
            <td>
                <div class="signature-space"></div>
                <div class="signature-box">Signature du Bénéficiaire</div>
            </td>
        </tr>
    </table>

    <div class="footer">
        Document généré électroniquement — {{ $account['name'] ?: 'COD Connect' }} — {{ $payment['code'] ?? '' }} — {{ $generated_at }}
    </div>
</body>
</html>
