<?php
require_once __DIR__ . '/../helpers/JWT.php';
require_once __DIR__ . '/../helpers/Response.php';
require_once __DIR__ . '/../helpers/RefreshToken.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../core/Database.php';

class AuthMiddleware
{
    public static function handle()
    {
        // 1. Get Authorization Header
        $headers = getallheaders();
        $authHeader = $headers['Authorization'] ?? $headers['authorization'] ?? null;
        $token = null;

        if ($authHeader && preg_match('/Bearer\s(\S+)/', $authHeader, $matches)) {
            $token = $matches[1];
        }

        // 2. Try Validating Access Token
        if ($token) {
            $userData = JWT::validate($token, $_ENV['JWT_SECRET']);
            if ($userData) {
                $_REQUEST['user'] = $userData;
                return;
            }
        }

        // 3. No Access Token? Check the Cookie!
        if (!isset($_COOKIE['refresh_token'])) {
            Response::send(false, "Unauthorized: No valid session", [], 401);
            exit;
        }

        $refreshToken = $_COOKIE['refresh_token'];

        // 4. Connect to DB to verify the cookie
        $database = new Database();
        $db = $database->connect();
        $userModel = new User($db);

        $tokenRow = $userModel->verifyRefreshToken($refreshToken);

        if (!$tokenRow) {
            // Bad Cookie -> Kill it and Fail
            setcookie('refresh_token', '', time() - 3600, '/');
            Response::send(false, "Unauthorized: Session Expired", [], 401);
            exit;
        }

        
        // If the user sent an expired token, make sure it belongs to the SAME user as the cookie.
        if ($token) {
            // Manually decode the expired token (skip expiry check)
            $parts = explode('.', $token);
            if (count($parts) === 3) {
                $payloadJson = base64_decode(str_replace(['-', '_'], ['+', '/'], $parts[1]));
                $expiredPayload = json_decode($payloadJson, true);

                $expiredUserId = $expiredPayload['user_id'] ?? null;
                $cookieUserId = $tokenRow['user_id'];

                if ($expiredUserId && $expiredUserId != $cookieUserId) {
                    Response::send(false, "Unauthorized: Access Token belongs to a different user.", [], 403);
                    exit;
                }
            }
        }

        // 5. AUTO-REFRESH SUCCESS!
        $userId = $tokenRow['user_id'];
        $user = $userModel->getUserById($userId);

        $jwtExpiry = time() + (int)($_ENV['JWT_ACCESS_LIFETIME'] ?? 30);
        $payload = [
            'user_id' => $user['id'],
            'email' => $user['email'],
            'iat' => time(),
            'exp' => $jwtExpiry
        ];
        $newAccessToken = JWT::encode($payload, $_ENV['JWT_SECRET']);

        // 6. Send New Token in Header
        header('X-New-Access-Token: ' . $newAccessToken);
        header('Access-Control-Expose-Headers: X-New-Access-Token');

        // 7. Attach User Data
        $_REQUEST['user'] = $payload;
    }
}
?>