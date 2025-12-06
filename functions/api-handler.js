// netlify/functions/api-handler.js

const mysql = require('mysql2/promise'); // Using promise-based client for async/await

// --- Database Configuration (Loaded from Netlify Environment Variables) ---
// IMPORTANT: You MUST set these DB_ variables in the Netlify Dashboard
const dbConfig = {
    host: process.env.DB_HOST, 
    user: process.env.DB_USER, 
    password: process.env.DB_PASSWORD, 
    database: process.env.DB_DATABASE, 
    port: process.env.DB_PORT || 3306,
    waitForConnections: true,
    connectionLimit: 10,
    queueLimit: 0
};

// --- Helper for generating standardized responses ---
const response = (statusCode, body) => ({
    statusCode,
    headers: {
        'Access-Control-Allow-Origin': '*', 
        'Access-Control-Allow-Headers': 'Content-Type',
        'Content-Type': 'application/json'
    },
    body: JSON.stringify(body)
});


// --- Main Handler for Netlify Function (Handles ALL CRUD methods) ---
exports.handler = async (event, context) => {
    const { httpMethod, body, queryStringParameters } = event;

    // Handle OPTIONS request for preflight (CORS)
    if (httpMethod === 'OPTIONS') {
        return response(200, { message: 'CORS Preflight successful' });
    }

    let connection;
    try {
        // Connect to the cloud database
        connection = await mysql.createConnection(dbConfig);
    } catch (error) {
        console.error("Database connection failed:", error);
        // Note: The original PHP showed the error message, but in production, we typically hide details.
        return response(500, { success: false, error: "Database connection failed. Check DB_HOST and firewall rules." });
    }

    try {
        switch (httpMethod) {
            case 'GET':
                // --- READ/FETCH COMMENTS ---
                const [comments] = await connection.execute(
                    "SELECT id, author_name, comment_text, rating, admin_reply_text, created_at FROM comments ORDER BY created_at DESC"
                );

                const formattedComments = comments.map(comment => ({
                    ...comment,
                    id: String(comment.id), 
                    admin_reply_text: comment.admin_reply_text || null 
                }));

                return response(200, { success: true, comments: formattedComments });

            case 'POST':
                // --- ADD NEW COMMENT ---
                const data = JSON.parse(body);
                const { author_name, comment_text, rating } = data;
                const parsedRating = parseInt(rating);

                // Validation check (matches PHP logic)
                if (!author_name || !comment_text || isNaN(parsedRating) || parsedRating < 1 || parsedRating > 5) {
                    return response(400, { success: false, error: 'Missing required fields or invalid rating (1-5).' });
                }

                const [postResult] = await connection.execute(
                    "INSERT INTO comments (author_name, comment_text, rating, created_at) VALUES (?, ?, ?, NOW())",
                    [String(author_name).trim(), String(comment_text).trim(), parsedRating]
                );

                return response(201, { success: true, message: 'Comment posted successfully.', id: postResult.insertId });

            case 'PUT':
                // --- ADMIN REPLY LOGIC (Updating an existing comment) ---
                const putData = JSON.parse(body);
                const { id: comment_id, admin_reply_text: reply_text } = putData;
                
                if (!comment_id || reply_text === undefined || reply_text === null) {
                    return response(400, { success: false, error: 'Missing comment ID or admin_reply_text.' });
                }

                const [updateResult] = await connection.execute(
                    "UPDATE comments SET admin_reply_text = ? WHERE id = ?",
                    [String(reply_text).trim(), comment_id]
                );
                
                if (updateResult.affectedRows > 0) {
                    return response(200, { success: true, message: 'Admin reply saved successfully.', comment_id });
                } else {
                    return response(404, { success: false, error: 'Comment not found or no change detected.' });
                }

            case 'DELETE':
                // --- DELETE COMMENT ---
                const commentIdToDelete = queryStringParameters.id; // ID comes from query string
                
                if (!commentIdToDelete) {
                    return response(400, { success: false, error: 'Missing comment ID for deletion.' });
                }

                const [deleteResult] = await connection.execute(
                    "DELETE FROM comments WHERE id = ?",
                    [commentIdToDelete]
                );

                if (deleteResult.affectedRows > 0) {
                    return response(200, { success: true, message: `Comment ID ${commentIdToDelete} deleted successfully.` });
                } else {
                    return response(404, { success: false, error: `Comment ID ${commentIdToDelete} not found or already deleted.` });
                }

            default:
                return response(405, { success: false, error: 'Method not allowed.' });
        }
    } catch (error) {
        console.error("API processing error:", error);
        return response(500, { success: false, error: `API processing failed: ${error.message}` });
    } finally {
        // IMPORTANT: Close the connection after processing
        if (connection) {
            connection.end();
        }
    }
};