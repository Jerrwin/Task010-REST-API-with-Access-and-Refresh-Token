<?php
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../helpers/Response.php';
require_once __DIR__ . '/../helpers/JWT.php';
require_once __DIR__ . '/../helpers/RefreshToken.php';

class AuthController
{
    private $userModel;

    public function __construct()
    {
        $database = new Database();
        $db = $database->connect();
        $this->userModel = new User($db);
    }

    // POST /api/register
    public function register()
    {
        $data = json_decode(file_get_contents("php://input"));

        if (!isset($data->name) || !isset($data->email) || !isset($data->password)) {
            Response::send(false, "Please provide name, email, and password", [], 400);
            return;
        }

        if (!preg_match('/^(?=.*[A-Z])(?=.*[\W_]).{8,}$/', $data->password)) {
            Response::send(false, "Password must be at least 8 chars, contain 1 Uppercase & 1 Special Character", [], 400);
            return;
        }

        if ($this->userModel->emailExists($data->email)) {
            Response::send(false, "Email already exists", [], 409);
            return;
        }

        $hashed_password = password_hash($data->password, PASSWORD_DEFAULT);

        if ($this->userModel->create($data->name, $data->email, $hashed_password)) {
            Response::send(true, "User registered successfully", [], 201);
        } else {
            Response::send(false, "User registration failed", [], 500);
        }
    }

    // POST /api/login
    public function login()
    {
        $data = json_decode(file_get_contents("php://input"));

        if (!isset($data->email) || !isset($data->password)) {
            Response::send(false, "Please provide email and password", [], 400);
            return;
        }

        $user = $this->userModel->getUserByEmail($data->email);

        if (!$user || !password_verify($data->password, $user['password'])) {
            Response::send(false, "Invalid credentials", [], 401);
            return;
        }

        $this->userModel->updateLoginStats($user['id']);

        // 1. Generate Access Token
        $jwtExpiry = time() + (int) ($_ENV['JWT_ACCESS_LIFETIME'] ?? 30);
        $payload = [
            'user_id' => $user['id'],
            'email' => $user['email'],
            'iat' => time(),
            'exp' => $jwtExpiry
        ];
        $accessToken = JWT::encode($payload, $_ENV['JWT_SECRET']);

        // 2. Generate Refresh Token
        $refreshData = RefreshToken::generate(); // Contains 'token' (RAW) and 'expiry'
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown';

        // 3. Store in DB (Model will HASH it automatically)
        $this->userModel->storeRefreshToken($user['id'], $refreshData['token'], $refreshData['expiry'], $userAgent);

        // 4. Calculate Cookie Lifetime from ENV
        $cookieLifetime = (int) $_ENV['REFRESH_TOKEN_LIFETIME'] ?? 600;

        // 5. Set Cookie with RAW Token and Env-based Lifetime
        setcookie(
            'refresh_token',
            $refreshData['token'], // RAW TOKEN (The Key)
            time() + $cookieLifetime,
            '/',
            '',
            false,
            true
        );

        // 6. Response with RAW Token and Expiry
        Response::send(true, "Login successful", [
            'access_token' => $accessToken,
            'access_token_expires_at' => date('Y-m-d H:i:s', $jwtExpiry),
            'refresh_token' => $refreshData['token'], // RAW TOKEN
            'refresh_token_expires_at' => $refreshData['expiry'],
            'user' => [
                'id' => $user['id'],
                'name' => $user['name'],
                'email' => $user['email']
            ]
        ]);
    }

    // POST /api/refresh
    public function refresh()
    {
        // 1. READ FROM JSON BODY (Not Cookie)
        $data = json_decode(file_get_contents("php://input"));

        if (!isset($data->refresh_token)) {
            Response::send(false, "Refresh Token is missing from Request Body", [], 400);
            return;
        }

        $incomingToken = $data->refresh_token;

        // 2. Verify validity
        $tokenRow = $this->userModel->verifyRefreshToken($incomingToken);

        if (!$tokenRow) {
            // Clear bad cookie
            setcookie('refresh_token', '', time() - 3600, '/');
            Response::send(false, "Invalid or Expired Refresh Token. Please Login again.", [], 401);
            return;
        }

        // 3. Delete Old
        $this->userModel->deleteRefreshToken($incomingToken);

        // 4. Get User & Generate New Tokens
        $user = $this->userModel->getUserById($tokenRow['user_id']);

        $jwtExpiry = time() + (int) ($_ENV['JWT_ACCESS_LIFETIME'] ?? 30);
        $payload = [
            'user_id' => $user['id'],
            'email' => $user['email'],
            'iat' => time(),
            'exp' => $jwtExpiry
        ];
        $newAccessToken = JWT::encode($payload, $_ENV['JWT_SECRET']);

        $newRefreshData = RefreshToken::generate();
        $newUserAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown';

        $this->userModel->storeRefreshToken($user['id'], $newRefreshData['token'], $newRefreshData['expiry'], $newUserAgent);

        // 5. SET NEW COOKIE (Fixed Variable Name)
        setcookie(
            'refresh_token',
            $newRefreshData['token'],
            time() + (int) ($_ENV['REFRESH_TOKEN_LIFETIME'] ?? 600),
            '/',
            '',
            false,
            true
        );

        Response::send(true, "Token Refreshed", [
            'access_token' => $newAccessToken,
            'access_token_expires_at' => date('Y-m-d H:i:s', $jwtExpiry),
            'refresh_token' => $newRefreshData['token'],
            'refresh_token_expires_at' => $newRefreshData['expiry']
        ]);
    }

    // GET /api/user/status
    public function status()
    {

        //Security Check (Validate Token & Auto-Refresh)
        AuthMiddleware::handle();

        // Middleware stores the valid user data in $_REQUEST['user']
        if (!isset($_REQUEST['user'])) {
            Response::send(false, "Unauthorized", [], 401);
            return;
        }

        $userId = $_REQUEST['user']['user_id'];

        // Fetch fresh data from DB
        $user = $this->userModel->getUserById($userId);
        $tokenInfo = $this->userModel->getTokenByUserId($userId);

        // Calc time left
        $expiryDate = new DateTime($tokenInfo['expires_at']);
        $now = new DateTime();
        $timeLeft = ($now > $expiryDate) ? "Expired" : $now->diff($expiryDate)->format('%a days, %h hours, %i minutes, %s seconds');

        Response::send(true, "User Status", [
            "status" => "Active",
            "username" => $user['name'],
            "email" => $user['email'],
            "session_time_left" => $timeLeft
        ]);
    }
}
?>