<?php
// PDFSplitMergeBot (PHP Version) - Webhook for Render.com
// Requires PHP >= 7.4 with GD and Zip support

// Load environment variables - IMPORTANT FOR RENDER.COM
$botToken = getenv('BOT_TOKEN');
if (!$botToken) {
    // Render.com pe agar BOT_TOKEN set nahi hai to error show karein
    die('ERROR: BOT_TOKEN environment variable not set!<br>
         Please set it in Render.com dashboard:<br>
         1. Go to your service<br>
         2. Click "Environment"<br>
         3. Add: BOT_TOKEN = your_bot_token_here');
}

// Check for Render.com specific variables
$renderUrl = getenv('RENDER_EXTERNAL_URL');
if (!$renderUrl) {
    $renderUrl = 'https://your-app-name.onrender.com'; // Fallback
}

define('BOT_TOKEN', $botToken);
define('API_URL', 'https://api.telegram.org/bot' . BOT_TOKEN . '/');
define('ERROR_LOG', 'error.log');
define('TEMP_DIR', __DIR__ . '/temp/');
define('MAX_FILE_SIZE', 20 * 1024 * 1024); // 20 MB
define('WEBHOOK_SECRET', getenv('WEBHOOK_SECRET') ?: 'your_webhook_secret_here');
define('RENDER_URL', $renderUrl);

// Ensure temp directory exists with proper permissions
if (!is_dir(TEMP_DIR)) {
    mkdir(TEMP_DIR, 0755, true);
    file_put_contents(TEMP_DIR . '/.htaccess', "Deny from all\n"); // Security
}

// Load composer autoloader
if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
} else {
    die('ERROR: Composer dependencies not installed!<br>
         Run: composer install<br>
         On Render.com, Dockerfile should handle this automatically.');
}

// ---------- Helper Functions ----------

function logError($msg) {
    $time = date('Y-m-d H:i:s');
    file_put_contents(ERROR_LOG, "[$time] $msg\n", FILE_APPEND);
    error_log($msg); // Also log to PHP error log for Render.com
}

function sendMessage($chat_id, $text, $keyboard = null) {
    $params = [
        'chat_id' => $chat_id,
        'text' => $text,
        'parse_mode' => 'HTML'
    ];
    if ($keyboard) {
        $params['reply_markup'] = json_encode(['inline_keyboard' => $keyboard]);
    }
    
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, API_URL . 'sendMessage');
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $params);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false); // For Render.com SSL
    curl_exec($ch);
    curl_close($ch);
}

function downloadFile($file_id) {
    try {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, API_URL . "getFile?file_id=$file_id");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        $response = curl_exec($ch);
        curl_close($ch);
        
        if (!$response) return false;
        
        $file_info = json_decode($response, true);
        if (!$file_info || !$file_info['ok']) return false;
        
        $file_path = $file_info['result']['file_path'];
        $tmp_name = TEMP_DIR . uniqid() . '_' . basename($file_path);
        
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, "https://api.telegram.org/file/bot" . BOT_TOKEN . "/" . $file_path);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        $data = curl_exec($ch);
        curl_close($ch);
        
        if (!$data || strlen($data) > MAX_FILE_SIZE) return false;
        
        $written = file_put_contents($tmp_name, $data);
        return $written ? $tmp_name : false;
        
    } catch (Exception $e) {
        logError("Download failed: " . $e->getMessage());
        return false;
    }
}

function getMainKeyboard() {
    return [
        [['text'=>'📄 Merge PDFs','callback_data'=>'merge'], ['text'=>'📑 Split PDF','callback_data'=>'split']],
        [['text'=>'❓ Help','callback_data'=>'help']]
    ];
}

// ---------- Core Logic ----------

function loadJobs() {
    $file = 'users.json';
    if (!file_exists($file)) {
        file_put_contents($file, json_encode([]));
    }
    
    $data = @file_get_contents($file);
    if (!$data) {
        logError("Failed to read users.json");
        return [];
    }
    
    $jobs = json_decode($data, true);
    return is_array($jobs) ? $jobs : [];
}

function saveJobs($jobs) {
    if (!is_array($jobs)) {
        logError("Invalid jobs array to save");
        return false;
    }
    
    $result = file_put_contents('users.json', json_encode($jobs));
    if (!$result) {
        logError("Failed to write users.json");
    }
    return $result;
}

// Process messages and callbacks
function processUpdate($update) {
    $jobs = loadJobs();
    
    $chat_id = $update['message']['chat']['id'] ?? $update['callback_query']['message']['chat']['id'] ?? null;
    if (!$chat_id) {
        logError("No chat_id in update: " . json_encode($update));
        return;
    }
    
    // Initialize job for this chat
    if (!isset($jobs[$chat_id])) {
        $jobs[$chat_id] = ['mode' => null, 'files' => []];
    }
    
    $text = $update['message']['text'] ?? '';
    $callback = $update['callback_query']['data'] ?? '';
    
    // Command handling
    if (strpos($text, '/start') === 0) {
        sendMessage($chat_id, "Welcome to <b>PDFSplitMergeBot</b>!\n\nUse the buttons below to Merge or Split PDFs.", getMainKeyboard());
        saveJobs($jobs);
        return;
    }
    
    if ($callback) {
        switch ($callback) {
            case 'merge':
                $jobs[$chat_id]['mode'] = 'merge';
                $jobs[$chat_id]['files'] = [];
                sendMessage($chat_id, "Merge session started.\nSend PDFs one by one. When done, send /done");
                break;
                
            case 'split':
                $jobs[$chat_id]['mode'] = 'split';
                $jobs[$chat_id]['files'] = [];
                sendMessage($chat_id, "Split session started.\nSend a single PDF to split into pages.");
                break;
                
            case 'help':
                sendMessage($chat_id, "Commands:\n/start - Show this message\nMerge PDFs: upload multiple PDFs then /done\nSplit PDF: upload one PDF\nFiles max 20 MB.");
                break;
        }
        saveJobs($jobs);
        return;
    }
    
    // Done command (only for merge)
    if ($text == '/done' && $jobs[$chat_id]['mode'] == 'merge') {
        if (empty($jobs[$chat_id]['files'])) {
            sendMessage($chat_id, "No files uploaded yet.");
            saveJobs($jobs);
            return;
        }
        
        sendMessage($chat_id, "Merging PDFs...");
        $mergedFile = TEMP_DIR . 'merged_' . uniqid() . '.pdf';
        
        try {
            $pdf = new \setasign\Fpdi\Fpdi();
            foreach ($jobs[$chat_id]['files'] as $f) {
                if (!file_exists($f)) continue;
                $pageCount = $pdf->setSourceFile($f);
                for ($i = 1; $i <= $pageCount; $i++) {
                    $tpl = $pdf->importPage($i);
                    $size = $pdf->getTemplateSize($tpl);
                    $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
                    $pdf->useTemplate($tpl);
                }
            }
            $pdf->Output($mergedFile, 'F');
            sendDocument($chat_id, $mergedFile, 'merged.pdf');
        } catch (Exception $e) {
            sendMessage($chat_id, "Merge failed: " . $e->getMessage());
            logError("Merge error: " . $e->getMessage());
        }
        
        // Cleanup
        foreach ($jobs[$chat_id]['files'] as $f) {
            if (file_exists($f)) @unlink($f);
        }
        $jobs[$chat_id] = ['mode' => null, 'files' => []];
        saveJobs($jobs);
        
        if (file_exists($mergedFile)) @unlink($mergedFile);
        return;
    }
    
    // Handle document uploads
    if (isset($update['message']['document'])) {
        $file_id = $update['message']['document']['file_id'];
        $tmp = downloadFile($file_id);
        if (!$tmp) {
            sendMessage($chat_id, "Failed to download PDF or file exceeds 20 MB.");
            saveJobs($jobs);
            return;
        }
        
        $mode = $jobs[$chat_id]['mode'];
        if ($mode == 'merge') {
            $jobs[$chat_id]['files'][] = $tmp;
            sendMessage($chat_id, "File received for merge. Send more or /done to merge.");
            saveJobs($jobs);
        } elseif ($mode == 'split') {
            sendMessage($chat_id, "Splitting PDF...");
            processSplit($chat_id, $tmp);
            
            // Cleanup
            $jobs[$chat_id] = ['mode' => null, 'files' => []];
            saveJobs($jobs);
        } else {
            sendMessage($chat_id, "No active session. Use the buttons to start Merge or Split.");
            saveJobs($jobs);
        }
        return;
    }
    
    saveJobs($jobs);
}

function sendDocument($chat_id, $file, $name) {
    if (!file_exists($file)) {
        sendMessage($chat_id, "Error: File not found");
        return;
    }
    
    $cfile = curl_file_create($file, 'application/pdf', $name);
    $post = ['chat_id' => $chat_id, 'document' => $cfile];
    
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, API_URL . 'sendDocument');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_exec($ch);
    curl_close($ch);
}

function processSplit($chat_id, $file) {
    try {
        $zip = new ZipArchive();
        $zipFile = TEMP_DIR . 'split_' . uniqid() . '.zip';
        if ($zip->open($zipFile, ZipArchive::CREATE) !== true) {
            throw new Exception("Cannot create ZIP");
        }
        
        $pdf = new \setasign\Fpdi\Fpdi();
        $pageCount = $pdf->setSourceFile($file);
        
        for ($i = 1; $i <= $pageCount; $i++) {
            $pdfPage = new \setasign\Fpdi\Fpdi();
            $tpl = $pdfPage->importPage($i, '/MediaBox', $file);
            $size = $pdfPage->getTemplateSize($tpl);
            $pdfPage->AddPage($size['orientation'], [$size['width'], $size['height']]);
            $pdfPage->useTemplate($tpl);
            
            $pageFile = TEMP_DIR . 'page_' . $i . '_' . uniqid() . '.pdf';
            $pdfPage->Output($pageFile, 'F');
            $zip->addFile($pageFile, "page_$i.pdf");
        }
        $zip->close();
        
        sendDocument($chat_id, $zipFile, 'pages.zip');
        
        // Cleanup temporary files
        for ($i = 1; $i <= $pageCount; $i++) {
            $pattern = TEMP_DIR . 'page_' . $i . '_*.pdf';
            foreach (glob($pattern) as $f) {
                if (file_exists($f)) @unlink($f);
            }
        }
        if (file_exists($zipFile)) @unlink($zipFile);
        if (file_exists($file)) @unlink($file);
        
    } catch (Exception $e) {
        sendMessage($chat_id, "Split failed: " . $e->getMessage());
        logError("Split error: " . $e->getMessage());
    }
}

// ---------- Render.com Specific Handler ----------

// Handle webhook directly in index.php (for Render.com simplicity)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Telegram webhook request
    $input = file_get_contents('php://input');
    $update = json_decode($input, true);
    
    if ($update) {
        // Respond quickly to Telegram (within 3 seconds)
        header('Content-Type: application/json');
        echo json_encode(['ok' => true]);
        
        // Process in background (important for Render.com)
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        
        // Process the update
        processUpdate($update);
    } else {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid update']);
    }
    exit;
}

// GET requests handling (for webhook setup and health checks)
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    
    // Health check endpoint for Render.com
    if ($_SERVER['REQUEST_URI'] === '/health' || $_SERVER['REQUEST_URI'] === '/healthcheck') {
        header('Content-Type: application/json');
        echo json_encode([
            'status' => 'ok',
            'time' => date('Y-m-d H:i:s'),
            'service' => 'PDF Telegram Bot',
            'temp_dir' => is_dir(TEMP_DIR) ? 'exists' : 'missing',
            'users_json' => file_exists('users.json') ? 'exists' : 'missing'
        ]);
        exit;
    }
    
    // Set webhook manually
    if (isset($_GET['setwebhook'])) {
        $webhook_url = RENDER_URL . '/'; // Root URL is index.php
        $result = @file_get_contents(API_URL . 'setWebhook?url=' . urlencode($webhook_url));
        echo "<h1>Webhook Setup</h1>";
        echo "<p>Setting webhook to: $webhook_url</p>";
        echo "<p>Result: " . ($result ?: 'No response') . "</p>";
        echo "<p><a href='/'>Back to home</a></p>";
        exit;
    }
    
    // Remove webhook
    if (isset($_GET['removewebhook'])) {
        $result = @file_get_contents(API_URL . 'deleteWebhook');
        echo "<h1>Webhook Removed</h1>";
        echo "<p>Result: " . ($result ?: 'No response') . "</p>";
        echo "<p><a href='/?setwebhook=1'>Set webhook again</a></p>";
        exit;
    }
    
    // Test endpoint
    if (isset($_GET['test'])) {
        echo "Bot is running!<br>";
        echo "BOT_TOKEN: " . (defined('BOT_TOKEN') ? 'Set (' . substr(BOT_TOKEN, 0, 10) . '...)' : 'Not set') . "<br>";
        echo "TEMP_DIR: " . (is_dir(TEMP_DIR) ? 'Exists' : 'Missing') . "<br>";
        echo "Render URL: " . RENDER_URL . "<br>";
        exit;
    }
}

// Default HTML page (for GET requests to root)
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PDF Split & Merge Telegram Bot</title>
    <style>
        body {
            font-family: Arial, sans-serif;
            max-width: 800px;
            margin: 0 auto;
            padding: 20px;
            background-color: #f5f5f5;
        }
        .container {
            background: white;
            padding: 30px;
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        h1 {
            color: #333;
            border-bottom: 2px solid #4CAF50;
            padding-bottom: 10px;
        }
        .status {
            background: #e8f5e9;
            padding: 15px;
            border-radius: 5px;
            margin: 20px 0;
        }
        .btn {
            display: inline-block;
            background: #4CAF50;
            color: white;
            padding: 10px 20px;
            text-decoration: none;
            border-radius: 5px;
            margin: 5px;
            transition: background 0.3s;
        }
        .btn:hover {
            background: #45a049;
        }
        .btn-danger {
            background: #f44336;
        }
        .btn-danger:hover {
            background: #d32f2f;
        }
        .btn-test {
            background: #2196F3;
        }
        .btn-test:hover {
            background: #1976D2;
        }
    </style>
</head>
<body>
    <div class="container">
        <h1>📄 PDF Split & Merge Telegram Bot</h1>
        
        <div class="status">
            <h3>Status Check:</h3>
            <p><strong>Bot Token:</strong> <?php echo defined('BOT_TOKEN') ? '✅ Set' : '❌ Not set'; ?></p>
            <p><strong>Temp Directory:</strong> <?php echo is_dir(TEMP_DIR) ? '✅ Exists' : '❌ Missing'; ?></p>
            <p><strong>Render URL:</strong> <?php echo RENDER_URL; ?></p>
            <p><strong>PHP Version:</strong> <?php echo PHP_VERSION; ?></p>
        </div>
        
        <h3>Quick Actions:</h3>
        <p>
            <a href="/?setwebhook=1" class="btn">✅ Set Webhook</a>
            <a href="/?removewebhook=1" class="btn btn-danger">❌ Remove Webhook</a>
            <a href="/health" class="btn btn-test">🔧 Health Check</a>
            <a href="/?test=1" class="btn btn-test">🧪 Test Bot</a>
        </p>
        
        <h3>Deployment Instructions:</h3>
        <ol>
            <li>Deploy this app on Render.com</li>
            <li>Set <code>BOT_TOKEN</code> environment variable</li>
            <li>Click "Set Webhook" button above</li>
            <li>Open Telegram and start your bot with <code>/start</code></li>
        </ol>
        
        <h3>Troubleshooting:</h3>
        <ul>
            <li>Check Render.com logs for errors</li>
            <li>Verify BOT_TOKEN is correct</li>
            <li>Use "Health Check" to verify setup</li>
            <li>Wait 30 seconds after deployment before setting webhook</li>
        </ul>
        
        <p style="margin-top: 30px; text-align: center; color: #666;">
            Powered by Render.com | PHP <?php echo PHP_VERSION; ?>
        </p>
    </div>
</body>
</html>