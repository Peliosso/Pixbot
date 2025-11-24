<?php

$token = "8030590195:AAEdjLaRQ9AKnL6LCAma23ylGCgBrjrGUEs";
$LIVEPIX_CLIENT_ID = "4be08991-a2d8-4b22-acbc-cf941293bae6";
$LIVEPIX_CLIENT_SECRET = "VJe13031zbYi94RaY4U/fx1gacHLueiue9SRjM/mRvDImiEx2Oo+/CJKRIuAgVy5VUr4dXSwTVCWpGmk2TmtNdZUROVOOHFKenLx5my/H6nXsLSxyFIMyQKLNEedIvfeN3Mrlncgl909lVmpCLCJekVb39pIX227YZkKmtXr4NI";

$apiURL = "https://api.telegram.org/bot$token/";

$update = json_decode(file_get_contents("php://input"), true);
$message = $update["message"]["text"] ?? '';
$chat_id = $update["message"]["chat"]["id"] ?? '';

function sendMessage($chat_id, $text) {
    global $apiURL;
    file_get_contents($apiURL . "sendMessage?chat_id=$chat_id&text=" . urlencode($text) . "&parse_mode=Markdown");
}

/* ================= TOKEN LIVEPIX ================= */

function obterTokenLivepix() {
    global $LIVEPIX_CLIENT_ID, $LIVEPIX_CLIENT_SECRET;

    $data = http_build_query([
        'grant_type' => 'client_credentials',
        'client_id' => $LIVEPIX_CLIENT_ID,
        'client_secret' => $LIVEPIX_CLIENT_SECRET,
        'scope' => 'payments:read payments:write wallet:read webhooks'
    ]);

    $opts = [
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => $data
        ]
    ];

    $context = stream_context_create($opts);
    $response = file_get_contents("https://oauth.livepix.gg/oauth2/token", false, $context);
    $json = json_decode($response, true);

    return $json['access_token'] ?? null;
}

/* ================= GERAR PAGAMENTO ================= */

function gerarPagamento($valor) {
    $token = obterTokenLivepix();
    if (!$token) return null;

    $payload = json_encode([
        "amount" => intval($valor * 100),
        "currency" => "BRL"
    ]);

    $opts = [
        'http' => [
            'method' => 'POST',
            'header' => "Authorization: Bearer $token\r\nContent-Type: application/json\r\n",
            'content' => $payload
        ]
    ];

    $context = stream_context_create($opts);
    $response = file_get_contents("https://api.livepix.gg/v2/payments", false, $context);
    $json = json_decode($response, true);

    return $json['data'] ?? null;
}

/* ================= CONSULTAR STATUS ================= */

function consultarPagamento($reference) {
    $token = obterTokenLivepix();
    if (!$token) return null;

    $opts = [
        'http' => [
            'method' => 'GET',
            'header' => "Authorization: Bearer $token\r\n"
        ]
    ];

    $context = stream_context_create($opts);
    $response = file_get_contents("https://api.livepix.gg/v2/payments?reference=$reference", false, $context);
    $json = json_decode($response, true);

    return $json['data'] ?? null;
}

/* ================= BOT ================= */

if ($message == "/start") {
    sendMessage($chat_id,
        "💳 *BOT PIX LIVEPIX*\n\nUse:\n/pagar 10\n\nValor mínimo: R$5,00"
    );
}

if (strpos($message, "/pagar") === 0) {

    $parts = explode(" ", $message);

    if (!isset($parts[1])) {
        sendMessage($chat_id, "❌ Use assim:\n/pagar 10");
        exit;
    }

    $valor = floatval(str_replace(",", ".", $parts[1]));

    if ($valor < 5) {
        sendMessage($chat_id, "❌ Valor mínimo é R$5,00");
        exit;
    }

    sendMessage($chat_id, "⏳ Gerando Pix...");

    $pagamento = gerarPagamento($valor);

    if (!$pagamento) {
        sendMessage($chat_id, "❌ Erro ao gerar Pix.");
        exit;
    }

    $reference = $pagamento['reference'] ?? $pagamento['id'];
    $copiaCola = $pagamento['pixCode'] ?? $pagamento['copyAndPaste'] ?? 'Indisponível';

    $msg = "✅ *PIX GERADO*\n\n".
           "💰 Valor: R$ $valor\n".
           "🔖 Ref: `$reference`\n\n".
           "*Copia e Cola:*\n`$copiaCola`\n\n".
           "⏱ Válido por 2 horas";

    sendMessage($chat_id, $msg);
}
?>
