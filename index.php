<?php
// ================== CONFIGURAÇÃO ==================
// Substitua pelas suas credenciais (cole aqui *somente* no servidor seguro)
$TELEGRAM_TOKEN = '8030590195:AAEdjLaRQ9AKnL6LCAma23ylGCgBrjrGUEs';
$LIVEPIX_CLIENT_ID = '4be08991-a2d8-4b22-acbc-cf941293bae6';
$LIVEPIX_CLIENT_SECRET = 'VJe13031zbYi94RaY4U/fx1gacHLueiue9SRjM/mRvDImiEx2Oo+/CJKRIuAgVy5VUr4dXSwTVCWpGmk2TmtNdZUROVOOHFKenLx5my/H6nXsLSxyFIMyQKLNEedIvfeN3Mrlncgl909lVmpCLCJekVb39pIX227YZkKmtXr4NI';

// URL pública onde este arquivo estará acessível (usado em redirectUrl e no painel Livepix webhook)
$BASE_URL = 'https://pixbot-2nzp.onrender.com'; // ajuste se necessário, sem barra final

// ==================================================
$TELEGRAM_API = "https://api.telegram.org/bot{$TELEGRAM_TOKEN}/";

$bodyRaw = file_get_contents('php://input');
$incoming = json_decode($bodyRaw, true);

// ---------- utilitárias ----------
function telegramSend($chat_id, $text, $extra = []) {
    global $TELEGRAM_API;
    $data = array_merge([
        'chat_id' => $chat_id,
        'text' => $text,
        'parse_mode' => 'Markdown'
    ], $extra);
    $url = $TELEGRAM_API . "sendMessage?" . http_build_query($data);
    @file_get_contents($url);
}

function safeJsonDecode($s){ $j = json_decode($s, true); return is_array($j) ? $j : null; }

// ---------- CACHE TOKEN LIVEPIX (arquivo) ----------
function getTokenCacheFile(){ return __DIR__ . '/livepix_token.json'; }

function saveTokenCache($obj){
    file_put_contents(getTokenCacheFile(), json_encode($obj));
}

function loadTokenCache(){
    $f = getTokenCacheFile();
    if (!file_exists($f)) return null;
    $j = json_decode(file_get_contents($f), true);
    if (!$j) return null;
    if (!isset($j['access_token']) || !isset($j['expires_at'])) return null;
    if ($j['expires_at'] <= time()) return null;
    return $j['access_token'];
}

function obterTokenLivepix(){
    global $LIVEPIX_CLIENT_ID, $LIVEPIX_CLIENT_SECRET;
    // tenta cache
    $cached = loadTokenCache();
    if ($cached) return $cached;

    $url = "https://oauth.livepix.gg/oauth2/token";
    $post = http_build_query([
        'grant_type' => 'client_credentials',
        'client_id' => $LIVEPIX_CLIENT_ID,
        'client_secret' => $LIVEPIX_CLIENT_SECRET
    ]);
    $opts = [
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => $post,
            'timeout' => 15
        ]
    ];
    $ctx = stream_context_create($opts);
    $resp = @file_get_contents($url, false, $ctx);
    if ($resp === false) return null;
    $json = safeJsonDecode($resp);
    if (!$json || !isset($json['access_token'])) return null;
    $token = $json['access_token'];
    $expires = isset($json['expires_in']) ? intval($json['expires_in']) : 3600;
    saveTokenCache(['access_token'=>$token, 'expires_at'=>time() + $expires - 60]);
    return $token;
}

// ---------- ARMAZENAMENTO DE PAGAMENTOS (arquivo) ----------
function paymentsFile(){ return __DIR__ . '/payments.json'; }
function loadPayments(){
    $f = paymentsFile();
    if (!file_exists($f)) return [];
    $j = json_decode(file_get_contents($f), true);
    return is_array($j) ? $j : [];
}
function savePayments($arr){
    file_put_contents(paymentsFile(), json_encode($arr, JSON_PRETTY_PRINT));
}

// ---------- CRIAR PAGAMENTO (Livepix) ----------
function criarPagamentoLivepix($valor, $description = 'Pagamento via Telegram Bot'){
    global $BASE_URL;
    $token = obterTokenLivepix();
    if (!$token) return ['error'=>'token_error'];

    // reference único
    $reference = uniqid('PIX_');

    $payload = [
        'amount' => intval(round($valor * 100)), // centavos
        'currency' => 'BRL',
        'reference' => $reference,
        'description' => $description,
        // redirectUrl pode ser sua página ou t.me link
        'redirectUrl' => $BASE_URL . '/retorno_livepix.php', 
        // opcional: metadata/custom fields se suportado
    ];

    $opts = [
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\nAuthorization: Bearer {$token}\r\n",
            'content' => json_encode($payload),
            'timeout' => 20
        ]
    ];
    $ctx = stream_context_create($opts);
    $url = 'https://api.livepix.gg/v2/payments';
    $resp = @file_get_contents($url, false, $ctx);
    if ($resp === false) {
        // tenta extrair erro do $http_response_header
        return ['error'=>'no_response'];
    }
    $json = safeJsonDecode($resp);
    if (!$json) return ['error'=>'invalid_response'];
    // o Livepix costuma devolver um objeto com "data"
    return $json;
}

// ---------- CONSULTAR PAGAMENTO (por reference) - fallback polling ----------
function consultarPagamentoLivepix($reference){
    $token = obterTokenLivepix();
    if (!$token) return null;
    $url = "https://api.livepix.gg/v2/payments?reference=" . urlencode($reference);
    $opts = ['http' => ['method'=>'GET','header'=>"Authorization: Bearer {$token}\r\n",'timeout'=>10]];
    $ctx = stream_context_create($opts);
    $resp = @file_get_contents($url, false, $ctx);
    if ($resp === false) return null;
    $json = safeJsonDecode($resp);
    return $json;
}

// =====================================================
// Detecta se esta requisição é do Telegram (update.message) ou Livepix (callback)
// Se for Telegram -> trata comandos
// Se for Livepix -> trata callback (notificação de pagamento)
// =====================================================

if (isset($incoming['message'])) {
    // ---------- REQUISIÇÃO TELEGRAM ----------
    $chat_id = $incoming['message']['chat']['id'];
    $text = trim($incoming['message']['text'] ?? '');

    if ($text === '/start') {
        telegramSend($chat_id, "*BOT PIX LIVEPIX*\n\nUse:\n`/pagar VALOR`\n\nEx: `/pagar 10`\nValor mínimo: *R$5,00*");
        exit;
    }

    if (stripos($text, '/pagar') === 0) {
        $parts = preg_split('/\s+/', $text);
        if (!isset($parts[1])) {
            telegramSend($chat_id, "❌ Use: `/pagar 10` (valor mínimo R$5,00)");
            exit;
        }
        $valor = floatval(str_replace(',', '.', $parts[1]));
        if ($valor < 5) {
            telegramSend($chat_id, "⚠️ Valor mínimo é *R$5,00*");
            exit;
        }

        // cria pagamento
        telegramSend($chat_id, "⏳ Gerando cobrança de R$ " . number_format($valor,2,',','.'). " ...");
        $res = criarPagamentoLivepix($valor, "Pagamento R$".number_format($valor,2,',','.'));

        if (isset($res['error'])) {
            telegramSend($chat_id, "❌ Erro ao criar pagamento (".$res['error']."). Verifique credenciais e logs.");
            exit;
        }

        // O retorno pode ter "data" com campos variados (copyAndPaste, pixCode, paymentUrl, redirectUrl, reference...)
        $data = $res['data'] ?? $res;
        $reference = $data['reference'] ?? ($data['id'] ?? uniqid('PIX_'));
        $copy = $data['copyAndPaste'] ?? $data['pixCode'] ?? ($data['payload'] ?? null);
        $paymentUrl = $data['paymentUrl'] ?? $data['redirectUrl'] ?? null;
        $amount = ($data['amount'] ?? intval($valor*100))/100;

        // registra mapping reference -> chat_id localmente para notificações
        $payments = loadPayments();
        $payments[$reference] = [
            'chat_id' => $chat_id,
            'amount' => $amount,
            'status' => 'pending',
            'created_at' => time()
        ];
        savePayments($payments);

        // monta mensagem ao usuário
        $msg = "✅ *PIX GERADO*\n\n".
               "💰 Valor: R$ ".number_format($amount,2,',','.')."\n".
               "🔖 Referência: `{$reference}`\n\n";

        if ($copy) {
            $msg .= "*Cópia e Cola:*\n`{$copy}`\n\n";
        }
        if ($paymentUrl) {
            $msg .= "[Pagar agora]({$paymentUrl})\n\n";
        }
        $msg .= "⏱ Válido por 2 horas. Assim que o pagamento for confirmado, eu aviso aqui.";

        telegramSend($chat_id, $msg, ['disable_web_page_preview' => false]);
        exit;
    }

    // opcional: comando para checar status manual por referência
    if (stripos($text, '/status') === 0) {
        $parts = preg_split('/\s+/', $text);
        if (!isset($parts[1])) { telegramSend($chat_id, "Use: /status REFERENCE"); exit; }
        $reference = $parts[1];
        $res = consultarPagamentoLivepix($reference);
        telegramSend($chat_id, "Resposta API Livepix:\n" . json_encode($res));
        exit;
    }

    // comando genérico
    telegramSend($chat_id, "Comando não reconhecido. Use /pagar VALOR");
    exit;
} else {
    // ---------- POSSÍVEL CALLBACK DO LIVEPIX ----------
    // Livepix normalmente envia JSON com informações do evento.
    // Verificamos corpo e tentamos extrair reference/status.
    $payload = safeJsonDecode($bodyRaw);
    if (!$payload) {
        // nada para fazer
        http_response_code(200);
        echo "ok";
        exit;
    }

    // Exemplo: $payload pode ter: event, data, reference, status, etc.
    // Ajuste conforme o formato real do Livepix no seu painel.
    // Vamos tentar obter reference de forma flexível:
    $reference = null;
    $status = null;
    if (isset($payload['data']['reference'])) {
        $reference = $payload['data']['reference'];
    } elseif (isset($payload['reference'])) {
        $reference = $payload['reference'];
    } elseif (isset($payload['data']['id'])) {
        $reference = $payload['data']['id'];
    }

    // tenta status
    if (isset($payload['data']['status'])) $status = $payload['data']['status'];
    if (isset($payload['status'])) $status = $payload['status'];

    // se não encontrou reference, responde 200 e sai
    if (!$reference) {
        http_response_code(200);
        echo "no_reference";
        exit;
    }

    // carrega mapping
    $payments = loadPayments();
    if (!isset($payments[$reference])) {
        // pagamento não criado por aqui — apenas log e responde OK
        http_response_code(200);
        echo "unknown_reference";
        exit;
    }

    // atualiza status no registro local
    $payments[$reference]['status'] = $status ?? 'unknown';
    $payments[$reference]['raw'] = $payload;
    savePayments($payments);

    // notifica usuário se status for pago/confirmed (ajuste para o valor que Livepix retornar, ex: 'paid' ou 'confirmed')
    $paidStates = ['paid','confirmed','success','settled','completed'];
    if ($status && in_array(strtolower($status), $paidStates)) {
        $chat_id = $payments[$reference]['chat_id'];
        telegramSend($chat_id, "✅ *PAGAMENTO CONFIRMADO*\n\nReferência: `{$reference}`\nValor: R$ ".number_format($payments[$reference]['amount'],2,',','.') );
    }

    // responde OK para Livepix
    http_response_code(200);
    echo "ok";
    exit;
}