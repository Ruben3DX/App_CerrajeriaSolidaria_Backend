<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="x-apple-disable-message-reformatting">
    <title>Confirmació de la teva comanda</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }

        html, body {
            height: 100%;
            width: 100%;
            margin: 0;
            padding: 0;
        }

        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background-color: #f8fafc;
            line-height: 1.5;
            -webkit-font-smoothing: antialiased;
        }

        .wrapper {
            width: 100%;
            height: 100%;
            table-layout: fixed;
            background-color: #f8fafc;
            padding: 20px 15px;
        }

        .container {
            max-width: 600px;
            margin: 0 auto;
            background-color: #ffffff;
            border-radius: 16px;
            overflow: hidden;
            border: 1px solid #e2e8f0;
            box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.05);
            padding: 0 30px;
        }

        .header {
            background-color: #ffffff;
            padding: 30px 0;
            text-align: center;
        }

        .content {
            padding: 30px 0;
            color: #334155;
        }

        .content h2 {
            color: #0f172a;
            font-size: 24px;
            font-weight: 700;
            margin-bottom: 28px;
            letter-spacing: -0.025em;
        }

        .content p {
            margin-bottom: 20px;
            font-size: 16px;
            color: #475569;
            line-height: 1.7;
        }

        .content ul {
            margin-bottom: 20px;
            padding-left: 20px;
        }

        .content li {
            margin-bottom: 10px;
            font-size: 16px;
            color: #475569;
            line-height: 1.7;
        }

        .button-container {
            text-align: center;
            margin: 40px 0;
        }

        .button {
            display: inline-block;
            background-color: #ea580c;
            color: #ffffff !important;
            padding: 16px 36px;
            text-decoration: none;
            border-radius: 10px;
            font-weight: 600;
            font-size: 16px;
            text-align: center;
            box-shadow: 0 4px 6px -1px rgba(234, 88, 12, 0.2);
        }

        .order-details {
            background-color: #f8fafc;
            border-radius: 10px;
            padding: 20px;
            margin: 30px 0;
        }

        .order-details h3 {
            color: #0f172a;
            font-size: 18px;
            font-weight: 600;
            margin-bottom: 15px;
        }

        .order-details p {
            margin-bottom: 8px;
        }

        .order-details strong {
            color: #0f172a;
        }

        .detail-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 12px;
        }

        .detail-table th,
        .detail-table td {
            padding: 10px 8px;
            border-bottom: 1px solid #e2e8f0;
            text-align: left;
            vertical-align: top;
            font-size: 14px;
            color: #475569;
        }

        .detail-table th {
            color: #0f172a;
            font-weight: 700;
            background-color: #f1f5f9;
        }

        .muted {
            color: #64748b;
            font-size: 13px;
        }

        .pack-product {
            padding-left: 14px;
        }

        .address-block {
            margin-top: 10px;
        }

        .address-block p {
            margin-bottom: 10px;
            font-size: 14px;
        }

        .divider {
            border: none;
            border-top: 1px solid #f1f5f9;
            margin: 40px 0;
        }

        .footer {
            padding: 30px 0;
            text-align: center;
            font-size: 13px;
            color: #64748b;
        }

        @media only screen and (max-width: 640px) {
            .wrapper { padding: 20px 10px; }
            .container { padding: 0 15px !important; }
            .content { padding: 20px 0 !important; }
            .button { width: 100% !important; box-sizing: border-box; }
        }
    </style>
</head>
<body>
    <div class="wrapper">
        <div class="container">
            <div class="header">
            </div>

            <div class="content">
                <h2>Gràcies per la teva compra!</h2>

                <p>Hola {{ $customerName ?: 'client/a' }},</p>

                <p>Hem rebut la teva comanda correctament. Moltes gràcies per confiar en nosaltres.</p>

                <div class="order-details">
                    <h3>Resum de la comanda</h3>
                    <p><strong>Data:</strong> {{ optional($order->created_at)->format('d/m/Y H:i') }}</p>
                    <p><strong>Comanda:</strong> {{ $orderId ?? 'XXXX' }}</p>
                    <p><strong>Mètode de pagament:</strong> {{ ucfirst($order->payment_method ?? '') }}</p>
                </div>

                <div class="order-details">
                    <h3>Productes comprats</h3>
                    <table class="detail-table" role="presentation">
                        <thead>
                            <tr>
                                <th>Producte</th>
                                <th>Quantitat</th>
                                <th>Extres</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($items as $item)
                                <tr>
                                    <td><strong>{{ $item['type'] === 'pack' ? 'Pack: ' : '' }}{{ $item['name'] }}</strong></td>
                                    <td>{{ $item['quantity'] }}</td>
                                    <td>
                                        @if($item['type'] === 'product')
                                            @if($item['installation_requested'])
                                                <div>Amb instal·lació</div>
                                            @endif
                                            @if($item['keys_requested'])
                                                <div>{{ $item['keys_quantity'] }} clau/s extra ({{ number_format($item['price_keys'], 2, ',', '.') }} €/unitat)</div>
                                            @endif
                                        @else
                                            <span class="muted">Productes inclosos a sota</span>
                                        @endif
                                    </td>
                                </tr>
                                @if($item['type'] === 'pack')
                                    @foreach($item['products'] as $packProduct)
                                        <tr>
                                            <td class="pack-product">{{ $packProduct['name'] }}</td>
                                            <td>{{ $packProduct['quantity'] }}</td>
                                            <td>
                                                @if($packProduct['installation_requested'])
                                                    <div>Amb instal·lació</div>
                                                @endif
                                                @if($packProduct['keys_requested'])
                                                    <div>{{ $packProduct['keys_quantity'] }} clau/s extra ({{ number_format($packProduct['price_keys'], 2, ',', '.') }} €/unitat)</div>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                @endif
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="order-details">
                    <h3>Direccions</h3>
                    <div class="address-block">
                        @if(!empty($addresses['shipping']))
                            <p><strong>Enviament:</strong><br>{{ $addresses['shipping'] }}</p>
                        @endif
                        @if(!empty($addresses['installation']))
                            <p><strong>Instal·lació:</strong><br>{{ $addresses['installation'] }}</p>
                        @endif
                        @if(!empty($addresses['billing']))
                            <p><strong>Facturació:</strong><br>{{ $addresses['billing'] }}</p>
                        @endif
                    </div>
                </div>

                <div class="button-container">
                    <a href="{{ $albaranUrl }}" class="button">Descarregar albarà</a>
                </div>

                <p>Si tens qualsevol dubte, no dubtis a contactar-nos.</p>

                <div style="margin-top: 40px; padding-top: 10px;">
                    <p style="margin-bottom: 0; color: #64748b; font-size: 15px;">Cordialment,</p>
                    <p style="font-weight: 700; color: #ea580c; font-size: 18px; margin-top: 5px;">Serralleria Solidària</p>
                </div>

                <hr class="divider">
            </div>
        </div>

        <div class="footer">
            <p>&copy; {{ date('Y') }} <strong>Serralleria Solidària</strong>. Tots els drets reservats.</p>
        </div>
    </div>
</body>
</html>
