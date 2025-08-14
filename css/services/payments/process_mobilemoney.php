<?php
/**
 * Mobile Money Payment Processor for JAIH Donations
 * Integrates with Collecto API for MTN and Airtel Mobile Money payments
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

// Collecto Mobile Money API Configuration
$collectoUsername = $_ENV['COLLECTO_USERNAME'] ?? 'your_username_here';
$collectoApiKey = $_ENV['COLLECTO_API_KEY'] ?? 'your_api_key_here';
$collectoEndpoint = 'https://collecto.cissytech.com/api/' . $collectoUsername;

/**
 * Send JSON response and exit
 */
function sendResponse($success, $data = []) {
    $response = ['success' => $success] + $data;
    echo json_encode($response);
    exit;
}

/**
 * Validate phone number (Ugandan format: 256XXXXXXXXX)
 */
function validatePhone($phone) {
    return preg_match('/^256\d{9}$/', $phone);
}

/**
 * Validate amount (minimum 1000 UGX)
 */
function validateAmount($amount) {
    return is_numeric($amount) && $amount >= 1000;
}

/**
 * Make API call to Collecto
 */
function callCollectoAPI($endpoint, $data, $apiKey) {
    $ch = curl_init();
    
    curl_setopt_array($ch, [
        CURLOPT_URL => $endpoint,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($data),
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'x-api-key: ' . $apiKey
        ],
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    
    curl_close($ch);
    
    if ($error) {
        return ['success' => false, 'error' => 'Network error: ' . $error];
    }
    
    $decodedResponse = json_decode($response, true);
    
    return [
        'success' => $httpCode >= 200 && $httpCode < 300,
        'httpCode' => $httpCode,
        'data' => $decodedResponse,
        'rawResponse' => $response
    ];
}

try {
    $input = file_get_contents('php://input');
    $data = json_decode($input, true);
    
    if (json_last_error() !== JSON_ERROR_NONE) {
        sendResponse(false, ['message' => 'Invalid JSON data']);
    }
    
    $requiredFields = ['name', 'phone', 'network', 'amount', 'reference'];
    foreach ($requiredFields as $field) {
        if (empty($data[$field])) {
            sendResponse(false, ['message' => "Missing required field: $field"]);
        }
    }
    
    $name = trim($data['name']);
    $phone = trim($data['phone']);
    $network = trim($data['network']);
    $amount = intval($data['amount']);
    $reference = trim($data['reference']);
    
    if (strlen($name) < 2) {
        sendResponse(false, ['message' => 'Name must be at least 2 characters long']);
    }
    
    if (!validatePhone($phone)) {
        sendResponse(false, ['message' => 'Invalid phone number. Please use format: 256XXXXXXXXX']);
    }
    
    if (!in_array($network, ['MTN', 'AIRTEL'])) {
        sendResponse(false, ['message' => 'Invalid network. Please select MTN or AIRTEL']);
    }
    
    if (!validateAmount($amount)) {
        sendResponse(false, ['message' => 'Invalid amount. Minimum donation is 1,000 UGX']);
    }
    
    if (strlen($reference) < 3) {
        sendResponse(false, ['message' => 'Invalid reference']);
    }
    
    $collectoData = [
        'paymentOption' => 'mobilemoney',
        'phone' => $phone,
        'amount' => $amount,
        'reference' => $reference
    ];
    
    $apiResponse = callCollectoAPI($collectoEndpoint . '/requestToPay', $collectoData, $collectoApiKey);
    
    if (!$apiResponse['success']) {
        error_log('Collecto API Error: ' . print_r($apiResponse, true));
        
        if ($apiResponse['httpCode'] === 401) {
            sendResponse(false, ['message' => 'Payment service authentication failed']);
        } elseif ($apiResponse['httpCode'] === 400) {
            sendResponse(false, ['message' => 'Invalid payment request. Please check your details']);
        } else {
            sendResponse(false, ['message' => 'Payment service temporarily unavailable. Please try again later']);
        }
    }
    
    $collectoResponse = $apiResponse['data'];
    
    $networkName = $network === 'MTN' ? 'MTN Mobile Money' : 'Airtel Money';
    $paymentInstructions = "Please complete your donation using $networkName:\n\n";
    $paymentInstructions .= "1. You will receive a payment prompt on your phone ($phone)\n";
    $paymentInstructions .= "2. Enter your Mobile Money PIN to authorize the payment\n";
    $paymentInstructions .= "3. You will receive a confirmation SMS once payment is complete\n\n";
    $paymentInstructions .= "Amount: " . number_format($amount) . " UGX\n";
    $paymentInstructions .= "Reference: $reference\n\n";
    $paymentInstructions .= "If you don't receive a prompt within 2 minutes, please try again or contact support.";
    
    sendResponse(true, [
        'transactionId' => $reference,
        'paymentInstructions' => $paymentInstructions,
        'amount' => $amount,
        'phone' => $phone,
        'network' => $network
    ]);
    
} catch (Exception $e) {
    error_log('Mobile Money Payment Error: ' . $e->getMessage());
    
    sendResponse(false, ['message' => 'An unexpected error occurred. Please try again later']);
}
?>
