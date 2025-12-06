<?php
// Set headers for CORS and JSON response
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");

// Handle OPTIONS request for preflight (CORS)
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// --- MySQL Database Configuration ---
$host = 'localhost';
$db   = 'comment_db'; // Ensure this matches the database name you created
$user = 'root';       // Default XAMPP user
$pass = '';           // Default XAMPP password (usually empty)
$charset = 'utf8mb4';

$dsn = "mysql:host=$host;dbname=$db;charset=$charset";
$options = [
    // Throw exceptions on errors
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    // Fetch rows as associative arrays
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    // Disable emulation for better security and performance
    PDO::ATTR_EMULATE_PREPARES   => false,
];

// --- Database Connection Function ---
function connectDB($dsn, $user, $pass, $options) {
    try {
        return new PDO($dsn, $user, $pass, $options);
    } catch (\PDOException $e) {
        // Return a 500 status and error message if connection fails
        http_response_code(500);
        // Display connection error for debugging in development environment
        echo json_encode(['success' => false, 'error' => "Database connection failed: " . $e->getMessage()]);
        exit();
    }
}

$pdo = connectDB($dsn, $user, $pass, $options);

// Get the request method
$method = $_SERVER['REQUEST_METHOD'];

switch ($method) {
    case 'GET':
        // --- READ/FETCH COMMENTS ---
        try {
            // Select all comments, ordered by creation date (newest first)
            $stmt = $pdo->query("SELECT id, author_name, comment_text, rating, admin_reply_text, created_at FROM comments ORDER BY created_at DESC");
            $comments = $stmt->fetchAll();

            // Format the result: The client-side JS expects 'id' as a string.
            $formatted_comments = array_map(function($comment) {
                $comment['id'] = (string)$comment['id'];
                // Ensure admin_reply_text is null if empty for cleaner JSON client processing
                if (empty($comment['admin_reply_text'])) {
                    $comment['admin_reply_text'] = null;
                }
                return $comment;
            }, $comments);

            http_response_code(200);
            echo json_encode(['success' => true, 'comments' => $formatted_comments]);
        } catch (\PDOException $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Failed to fetch comments: ' . $e->getMessage()]);
        }
        break;

    case 'POST':
        // --- ADD NEW COMMENT ---
        $input = file_get_contents("php://input");
        $data = json_decode($input, true);

        // --- VALIDATION CHECK ---
        if (empty($data['author_name']) || 
            empty($data['comment_text']) || 
            !isset($data['rating']) || 
            !is_numeric($data['rating'])) {
            
            http_response_code(400); 
            echo json_encode(['success' => false, 'error' => 'Missing required fields (Name, Comment, or valid Rating).']);
            exit();
        }

        $rating = (int) $data['rating'];
        if ($rating < 1 || $rating > 5) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Rating must be between 1 and 5.']);
            exit();
        }

        try {
            // Use prepared statements to prevent SQL injection
            $stmt = $pdo->prepare("INSERT INTO comments (author_name, comment_text, rating) VALUES (?, ?, ?)");
            $stmt->execute([
                trim($data['author_name']),
                trim($data['comment_text']),
                $rating
            ]);

            http_response_code(201);
            echo json_encode(['success' => true, 'message' => 'Comment and rating posted successfully.', 'id' => $pdo->lastInsertId()]);

        } catch (\PDOException $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Failed to post comment: ' . $e->getMessage()]);
        }
        break;

    case 'PUT':
        // --- ADMIN REPLY LOGIC (Updating an existing comment) ---
        $input = file_get_contents("php://input");
        $data = json_decode($input, true);

        // Required fields for reply
        if (empty($data['id']) || !isset($data['admin_reply_text'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Missing comment ID or admin_reply_text.']);
            exit();
        }

        $comment_id = $data['id'];
        $reply_text = trim($data['admin_reply_text']);
        
        try {
            // Use prepared statements
            $stmt = $pdo->prepare("UPDATE comments SET admin_reply_text = ? WHERE id = ?");
            $result = $stmt->execute([$reply_text, $comment_id]);

            // Check if the update was successful and actually modified a row
            if ($result && $stmt->rowCount() > 0) {
                http_response_code(200);
                echo json_encode(['success' => true, 'message' => 'Admin reply saved successfully.', 'comment_id' => $comment_id]);
            } else {
                // This could mean the ID didn't exist, or the reply text was identical to the existing one
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Comment not found or no change detected.']);
            }
        } catch (\PDOException $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Failed to update admin reply: ' . $e->getMessage()]);
        }
        break; 

        case  'DELETE':
            
            if (!isset($_GET['id']) || empty($_GET['id'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Missing comment ID for deletion.']);
        exit();
    }

    $commentId = $_GET['id'];
    try {
        // Use prepared statement to safely delete the comment
        $stmt = $pdo->prepare("DELETE FROM comments WHERE id = :id");
        $stmt->bindParam(':id', $commentId, PDO::PARAM_INT);
        $stmt->execute();

        // Check how many rows were affected (deleted)
        if ($stmt->rowCount() > 0) {
            http_response_code(200);
            echo json_encode(['success' => true, 'message' => 'Comment ID ' . $commentId . ' deleted successfully.']);
        } else {
            // If 0 rows were affected, the comment ID likely does not exist
            http_response_code(404); // Not Found
            echo json_encode(['success' => false, 'error' => 'Comment ID ' . $commentId . ' not found or already deleted.']);
        }

    } catch (\PDOException $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Database error during deletion: ' . $e->getMessage()]);
    }
    break;

    default:
        // Method Not Allowed
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed.']);
        break;
}
?>