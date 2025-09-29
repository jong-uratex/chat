<?php
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

session_start();

// Initialize session variables
if (!isset($_SESSION['chat_history'])) {
    $_SESSION['chat_history'] = [];
}
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
if (!isset($_SESSION['last_activity']) || (time() - $_SESSION['last_activity'] > 3600)) {
    session_unset();
    session_destroy();
    session_start();
    $_SESSION['chat_history'] = [];
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$_SESSION['last_activity'] = time();

$bot_response = '';
$error_message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
        $error_message = 'Invalid CSRF token';
    } else {
        $input = filter_input(INPUT_POST, 'message', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        
        if (empty($input)) {
            $error_message = 'Please enter a message';
        } else {
            // Include the new Shopify fetcher
            include_once 'shopify_fetcher.php';
            
            // Improved price query detection
            $price_keywords = ['price', 'cost', 'how much', 'expensive', 'cheaper', 'pricing'];
            $is_price_query = false;
            $tokens = array_map('strtolower', explode(' ', $input));
            foreach ($price_keywords as $keyword) {
                if (in_array(strtolower($keyword), $tokens)) {
                    $is_price_query = true;
                    break;
                }
            }

            if ($is_price_query) {
                // User is asking about a price, try to get product data
                $products = fetchShopifyProducts();
                
                if (isset($products['error'])) {
                    $error_message = 'Sorry, I am unable to fetch product data at this time: ' . $products['details'];
                } elseif (!empty($products)) {
                    // Improved product matching
                    $found_product = null;
                    foreach ($products as $product) {
                        $title_tokens = array_map('strtolower', explode(' ', $product['title']));
                        if (count(array_intersect($tokens, $title_tokens)) > 0) {
                            $found_product = $product;
                            break;
                        }
                    }
                    
                    if ($found_product) {
                        $bot_response = "The price for the " . htmlspecialchars($found_product['title'], ENT_QUOTES, 'UTF-8') . " is " . $found_product['currency'] . " " . number_format($found_product['price'], 2) . ".";
                        $_SESSION['chat_history'][] = ['role' => 'user', 'parts' => [['text' => $input]]];
                        $_SESSION['chat_history'][] = ['role' => 'model', 'parts' => [['text' => $bot_response]]];
                    } else {
                        $bot_response = "I couldn't find a specific product matching your query. Please be more specific, or visit our website at https://uratex.com.ph for a full list of products and prices.";
                        $_SESSION['chat_history'][] = ['role' => 'user', 'parts' => [['text' => $input]]];
                        $_SESSION['chat_history'][] = ['role' => 'model', 'parts' => [['text' => $bot_response]]];
                    }
                } else {
                    $error_message = 'Sorry, I am unable to fetch product data at this time. Please try again later.';
                }
            } else {
                // Proceed with the regular Gemini API call
                $apiKey = getenv('AIzaSyDeMg25pOWdDaidCw7dqAUcRZpP5mjy2G8');
                if (empty($apiKey)) {
                    $error_message = 'API configuration error. Please contact support.';
                    error_log('Gemini API key not set.');
                } else {
                    $apiUrl = "https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash-preview-05-20:generateContent?key=" . $apiKey;

                    // Initialize conversation and merge with initial context
                    $conversation = [];
                    $initial_context = include 'conversation.php';
                    
                    if (is_array($initial_context)) {
                        $conversation = array_merge($initial_context, $_SESSION['chat_history']);
                    } else {
                        $conversation = $_SESSION['chat_history'];
                        error_log('Failed to load initial conversation context.');
                    }

                    $conversation[] = ['role' => 'user', 'parts' => [['text' => $input]]];

                    $data = [
                        'contents' => $conversation,
                        'generationConfig' => [
                            'temperature' => 1,
                            'topK' => 64,
                            'topP' => 0.95,
                            'maxOutputTokens' => 8192,
                            'responseMimeType' => 'text/plain'
                        ]
                    ];

                    // Retry logic for API calls
                    $maxRetries = 3;
                    $retryDelay = 2; // seconds
                    $attempt = 0;

                    do {
                        $ch = curl_init($apiUrl);
                        curl_setopt_array($ch, [
                            CURLOPT_RETURNTRANSFER => true,
                            CURLOPT_POST => true,
                            CURLOPT_POSTFIELDS => json_encode($data),
                            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                            CURLOPT_TIMEOUT => 30,
                            CURLOPT_CONNECTTIMEOUT => 10
                        ]);

                        $response = curl_exec($ch);
                        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

                        if (curl_errno($ch)) {
                            $error_message = 'API Error: ' . curl_error($ch);
                            error_log('cURL Error: ' . curl_error($ch));
                        } elseif ($httpCode === 429) {
                            $error_message = 'API rate limit exceeded. Retrying...';
                            error_log('API rate limit exceeded. Attempt ' . ($attempt + 1));
                            sleep($retryDelay * ($attempt + 1));
                        } elseif ($httpCode !== 200) {
                            $error_message = 'API Error: HTTP ' . $httpCode;
                            error_log('API Error: HTTP ' . $httpCode);
                        } else {
                            $result = json_decode($response, true);
                            
                            if (json_last_error() !== JSON_ERROR_NONE) {
                                $error_message = 'Invalid API response format';
                                error_log('JSON decode error: ' . json_last_error_msg());
                            } elseif (isset($result['error'])) {
                                $error_message = 'API Error: ' . $result['error']['message'];
                                error_log('API Error: ' . $result['error']['message']);
                            } elseif (isset($result['candidates'][0]['content']['parts'][0]['text'])) {
                                $bot_response = htmlspecialchars($result['candidates'][0]['content']['parts'][0]['text'], ENT_QUOTES, 'UTF-8');
                                
                                $_SESSION['chat_history'][] = ['role' => 'user', 'parts' => [['text' => $input]]];
                                $_SESSION['chat_history'][] = ['role' => 'model', 'parts' => [['text' => $bot_response]]];
                                
                                // Limit session size
                                if (count($_SESSION['chat_history']) > 100) {
                                    array_shift($_SESSION['chat_history']);
                                }
                            } else {
                                $error_message = 'Unexpected API response structure';
                                error_log('Unexpected API response structure');
                            }
                        }
                        curl_close($ch);
                        $attempt++;
                    } while ($httpCode === 429 && $attempt < $maxRetries);

                    if ($httpCode === 429 && $attempt >= $maxRetries) {
                        $error_message = 'API rate limit exceeded after multiple attempts.';
                        error_log('API rate limit exceeded after ' . $maxRetries . ' attempts.');
                    }
                }
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Polybot - Uratex Philippines</title>
    <style>
        :root {
            --primary-color: #007bff;
            --background-color: #f0f2f5;
            --chat-bg: #fff;
            --user-message-bg: #0084ff;
            --bot-message-bg: #e4e6eb;
            --text-color: #333;
            --border-color: #e0e0e0;
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            background-color: var(--background-color);
            display: flex;
            justify-content: center;
            align-items: center;
            min-height: 100vh;
            padding: 20px;
        }

        .messenger-container {
            background-color: var(--chat-bg);
            border-radius: 12px;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.1);
            width: 100%;
            max-width: 400px;
            height: 600px;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }

        .header {
            background-color: var(--primary-color);
            color: white;
            padding: 15px;
            text-align: center;
            font-size: 18px;
            font-weight: bold;
        }

        .chat-history {
            flex-grow: 1;
            padding: 15px;
            overflow-y: auto;
            display: flex;
            flex-direction: column;
            gap: 10px;
        }

        .message {
            display: flex;
            margin-bottom: 10px;
            word-break: break-word;
        }

        .message-box {
            padding: 10px 15px;
            border-radius: 18px;
            max-width: 75%;
            line-height: 1.4;
        }

        .message.user {
            justify-content: flex-end;
        }

        .message.user .message-box {
            background-color: var(--user-message-bg);
            color: white;
            border-bottom-right-radius: 2px;
        }

        .message.bot {
            justify-content: flex-start;
        }

        .message.bot .message-box {
            background-color: var(--bot-message-bg);
            color: var(--text-color);
            border-bottom-left-radius: 2px;
        }

        .error-message {
            color: #dc3545;
            text-align: center;
            padding: 10px;
        }

        .input-container {
            border-top: 1px solid var(--border-color);
            padding: 10px;
            background-color: var(--chat-bg);
        }

        .input-container form {
            display: flex;
            gap: 10px;
            align-items: center;
        }

        .input-container textarea {
            flex-grow: 1;
            border: 1px solid var(--border-color);
            border-radius: 20px;
            padding: 10px 15px;
            resize: none;
            font-size: 14px;
            min-height: 40px;
            max-height: 100px;
        }

        .input-container button {
            background-color: var(--primary-color);
            color: white;
            border: none;
            border-radius: 50%;
            width: 40px;
            height: 40px;
            display: flex;
            justify-content: center;
            align-items: center;
            cursor: pointer;
            font-size: 20px;
            transition: background-color 0.3s ease;
        }

        .input-container button:hover {
            background-color: #0056b3;
        }

        @media (max-width: 480px) {
            .messenger-container {
                height: 100vh;
                border-radius: 0;
            }
        }

        .loading {
            display: none;
            text-align: center;
            padding: 10px;
            color: var(--text-color);
        }
    </style>
</head>
<body>
    <div class="messenger-container">
        <div class="header">
            Polybot - Uratex Philippines
        </div>
        <div class="chat-history">
            <?php if (!empty($error_message)): ?>
                <div class="error-message"><?php echo htmlspecialchars($error_message); ?></div>
            <?php endif; ?>
            
            <?php if (empty($_SESSION['chat_history'])): ?>
                <div class="message bot">
                    <div class="message-box">Greetings! 👋 I'm Polybot, your friendly AI assistant from Uratex Philippines. How can I help you today? 😊</div>
                </div>
            <?php else: ?>
                <?php foreach ($_SESSION['chat_history'] as $msg): ?>
                    <div class="message <?php echo $msg['role'] === 'user' ? 'user' : 'bot'; ?>">
                        <div class="message-box"><?php echo nl2br(htmlspecialchars($msg['parts'][0]['text'])); ?></div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
            <div class="loading">Loading...</div>
        </div>
        <div class="input-container">
            <form method="post" action="">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                <textarea name="message" placeholder="Type a message..." required></textarea>
                <button type="submit">&#9654;</button>
            </form>
        </div>
    </div>
    <script>
        // Auto-scroll to bottom of chat
        const chatHistory = document.querySelector('.chat-history');
        chatHistory.scrollTop = chatHistory.scrollHeight;

        // Auto-resize textarea
        const textarea = document.querySelector('textarea');
        textarea.addEventListener('input', function() {
            this.style.height = 'auto';
            this.style.height = `${this.scrollHeight}px`;
        });

        // Client-side validation and loading indicator
        document.querySelector('form').addEventListener('submit', function(e) {
            if (!textarea.value.trim()) {
                e.preventDefault();
                alert('Please enter a message');
                return;
            }
            document.querySelector('.loading').style.display = 'block';
        });
    </script>
</body>
</html>
<?php
// Log errors to a file
if (!empty($error_message)) {
    error_log($error_message);
}
?>