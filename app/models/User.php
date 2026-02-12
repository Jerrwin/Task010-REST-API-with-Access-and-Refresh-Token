<?php
class User
{
    private $conn;
    private $table = 'users';

    public function __construct($db)
    {
        $this->conn = $db;
    }

    // 1. Create User (Register)
    public function create($name, $email, $password)
    {
        $query = "INSERT INTO " . $this->table . " (name, email, password) VALUES (?, ?, ?)";
        $stmt = $this->conn->prepare($query);

        // Sanitize inputs
        $name = htmlspecialchars(strip_tags($name));
        $email = htmlspecialchars(strip_tags($email));

        $stmt->bind_param("sss", $name, $email, $password);

        return $stmt->execute();
    }

    // 2. Check Email Availability
    public function emailExists($email)
    {
        $query = "SELECT id FROM " . $this->table . " WHERE email = ? LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bind_param("s", $email);
        $stmt->execute();
        $stmt->store_result();
        return $stmt->num_rows > 0;
    }

    // 3. Get User by Email (Login)
    public function getUserByEmail($email)
    {
        $query = "SELECT id, name, email, password FROM " . $this->table . " WHERE email = ? LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bind_param("s", $email);

        if ($stmt->execute()) {
            return $stmt->get_result()->fetch_assoc();
        }
        return null;
    }

    // 4. Get User by ID (Profile/Status)
    public function getUserById($id)
    {
        $query = "SELECT * FROM " . $this->table . " WHERE id = ? LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bind_param("i", $id);

        if ($stmt->execute()) {
            return $stmt->get_result()->fetch_assoc();
        }
        return null;
    }

    // REFRESH TOKEN MANAGEMENT

    // 5. Hash & Store Token (Upsert: Update if exists, Insert if new)
    public function storeRefreshToken($userId, $rawToken, $expiry, $userAgent = 'Unknown')
    {
        $tokenHash = hash('sha256', $rawToken); // Security: Store hash, not raw token

        $query = "INSERT INTO refresh_tokens (user_id, token_hash, expires_at, user_agent) 
                  VALUES (?, ?, ?, ?)
                  ON DUPLICATE KEY UPDATE 
                  token_hash = VALUES(token_hash), 
                  expires_at = VALUES(expires_at), 
                  user_agent = VALUES(user_agent)";

        $stmt = $this->conn->prepare($query);
        $stmt->bind_param("isss", $userId, $tokenHash, $expiry, $userAgent);

        return $stmt->execute();
    }

    // 6. Verify Token (Hash Input & Check Expiry)
    public function verifyRefreshToken($incomingRawToken)
    {
        $incomingHash = hash('sha256', $incomingRawToken);

        $query = "SELECT * FROM refresh_tokens 
                  WHERE token_hash = ? 
                  AND expires_at > NOW() LIMIT 1";

        $stmt = $this->conn->prepare($query);
        $stmt->bind_param("s", $incomingHash);

        if ($stmt->execute()) {
            return $stmt->get_result()->fetch_assoc();
        }
        return null;
    }

    // 7. Revoke Token (Hash & Delete)
    public function deleteRefreshToken($rawToken)
    {
        $tokenHash = hash('sha256', $rawToken);

        $query = "DELETE FROM refresh_tokens WHERE token_hash = ?";
        $stmt = $this->conn->prepare($query);
        $stmt->bind_param("s", $tokenHash);

        return $stmt->execute();
    }

    // 8. Update Login Statistics
    public function updateLoginStats($userId)
    {
        $query = "UPDATE " . $this->table . " SET login_count = login_count + 1, last_login_at = NOW() WHERE id = ?";
        $stmt = $this->conn->prepare($query);
        $stmt->bind_param("i", $userId);
        return $stmt->execute();
    }

    // 9. Get Active Session Info
    public function getTokenByUserId($userId)
    {
        $query = "SELECT user_agent, expires_at FROM refresh_tokens WHERE user_id = ? LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bind_param("i", $userId);

        if ($stmt->execute()) {
            return $stmt->get_result()->fetch_assoc();
        }
        return null;
    }
}
?>