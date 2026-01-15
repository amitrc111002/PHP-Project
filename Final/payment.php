<?php
require_once 'vendor/autoload.php';
require_once 'productconnection.php';
require_once 'functions.php';
require_once __DIR__ . '/vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__);
$dotenv->load();
$stripeKey = $_ENV['STRIPE_SECRET_KEY'];
use Stripe\Stripe;
use Stripe\Checkout\Session;

Stripe::setApiKey($stripeKey);
session_start();

$protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http";
$host = $_SERVER['HTTP_HOST'];
$current_dir = dirname($_SERVER['PHP_SELF']);
$base_url = rtrim($protocol . "://" . $host . $current_dir, '/');

if(!isset($_SESSION['user_id']) || empty($_SESSION['cart'])) 
{
    header("Location: homepage.php");
    exit;
}

$errors = [];

if (isset($_GET['session_id'])) {
    try 
    {
        $checkout_session = Session::retrieve($_GET['session_id']);
        $userEmail = $checkout_session->metadata->customer_email;

        $pdo->beginTransaction();
        $total_price = 0;
        $items_to_process = [];

        foreach($_SESSION['cart'] as $p_id => $qty)
        {

            $stmt = $pdo->prepare("SELECT id, name, price FROM products WHERE id = ?");
            $stmt->execute([$p_id]);
            $product = $stmt->fetch();
            $total_price += ($product['price'] * $qty);
        }

        $stmt = $pdo->prepare("INSERT INTO orders (user_id, total_price, customer_email, status) VALUES (?, ?, ?, 'pending')");
        $stmt->execute([$_SESSION['user_id'], $total_price, $userEmail]);
        $order_id = $pdo->lastInsertId();

        foreach($_SESSION['cart'] as $p_id => $qty)
        {
            $stmt = $pdo->prepare("SELECT price FROM products WHERE id = ?");
            $stmt->execute([$p_id]);
            $price = $stmt->fetchColumn();
            
            $stmtItem = $pdo->prepare("INSERT INTO order_items (order_id, product_id, quantity, price) VALUES (?, ?, ?, ?)");
            $stmtItem->execute([$order_id, $p_id, $qty, $price]);
        }

        $pdo->commit();
        unset($_SESSION['cart']);
        header("Location: orders.php?success=1");
        exit;

    } 
    catch (Exception $e) 
    {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $errors[] = "Checkout Error: " . $e->getMessage();
    }
}

if($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['process_payment'])) 
{
    $userEmail = trim($_POST['email']);
    
    if (!filter_var($userEmail, FILTER_VALIDATE_EMAIL)) 
    {
        $errors[] = "A valid email is required for the order receipt.";
    } 
    else 
    {
        $line_items = [];
        foreach($_SESSION['cart'] as $p_id => $qty) 
        {
            $stmt = $pdo->prepare("SELECT name, price FROM products WHERE id = ?");
            $stmt->execute([$p_id]);
            $product = $stmt->fetch();
            if ($product) 
            {
                $line_items[] = [
                    'price_data' => [
                        'currency' => 'usd',
                        'product_data' => ['name' => $product['name']],
                        'unit_amount' => $product['price'] * 100,
                    ],
                    'quantity' => $qty,
                ];
            }
        }

        try 
        {
            $checkout_session = Session::create([
                'payment_method_types' => ['card'],
                'line_items' => $line_items,
                'mode' => 'payment',
                'metadata' => ['customer_email' => $userEmail],
                'success_url' => $base_url . '/payment.php?session_id={CHECKOUT_SESSION_ID}',
                'cancel_url' => $base_url . '/cart.php',
            ]);

            header("Location: " . $checkout_session->url);
            exit;
        } 
        catch (Exception $e) 
        {
            $errors[] = "Stripe Error: " . $e->getMessage();
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Stripe Checkout | STOCKPRO</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-slate-50 min-h-screen flex items-center justify-center p-6">
    <div class="max-w-md w-full bg-white rounded-3xl shadow-xl p-8 border border-slate-100">
        <div class="text-center mb-8">
            <h1 class="text-2xl font-black text-slate-800">Secure Payment</h1>
            <p class="text-slate-400 text-sm">Enter your email to receive your order receipt.</p>
        </div>
        
        <?php displayMessages($errors); ?>

        <form method="POST" class="space-y-6">
            <div class="bg-indigo-50 p-6 rounded-2xl border border-indigo-100">
                <div class="flex justify-between items-center mb-4">
                    <span class="text-indigo-600 font-bold uppercase text-xs tracking-widest">Total Amount</span>
                    <span class="text-2xl font-black text-indigo-700">$<?= number_format($_POST['total_hidden'] ?? 0, 2) ?></span>
                </div>
                
                <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Receipt Email</label>
                <input type="email" name="email" required placeholder="email@example.com"
                       class="w-full px-4 py-3 rounded-xl border border-indigo-200 outline-none focus:ring-2 focus:ring-indigo-500 transition">
            </div>

            <input type="hidden" name="total_hidden" value="<?= htmlspecialchars($_POST['total_hidden'] ?? 0) ?>">
            
            <button type="submit" name="process_payment" class="w-full bg-slate-900 text-white py-4 rounded-2xl font-bold hover:bg-indigo-600 transition shadow-xl flex items-center justify-center gap-3">
                Pay with Stripe
            </button>
        </form>
    </div>
</body>
</html>