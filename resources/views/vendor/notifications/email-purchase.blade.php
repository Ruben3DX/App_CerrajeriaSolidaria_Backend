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

                <p>Hem rebut la teva comanda correctament. A continuació tens els detalls de la teva compra:</p>

                <div class="order-details">
                    <h3>Resum de la comanda</h3>
                    <p><strong>Data:</strong> {{ now()->format('d/m/Y H:i') }}</p>
                    <p><strong>Comanda:</strong> #{{ $orderId ?? 'XXXX' }}</p>
                </div>

                <p>Pots descarregar el teu albarà des del teu panell d'usuari a la nostra web, consultant el número de comanda <strong>#{{ $orderId ?? 'XXXX' }}</strong>.</p>

                <p>Si no tens un compte registrat i necessites rebre el teu albarà, posa't en contacte amb nosaltres i te l'enviarem al teu correu. <em>(Nota: en cas que l'albarà no estigui adjunt en aquest correu, pots sol·licitar-lo tal com s'indica més amunt).</em></p>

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