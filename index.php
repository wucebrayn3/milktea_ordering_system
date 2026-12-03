<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/config.php';

$functionsFile = __DIR__ . '/functions.php';

if (!file_exists($functionsFile)) {
    die('ERROR: functions.php not found at: ' . $functionsFile);
}

require_once $functionsFile;

if (!function_exists('verify_csrf')) {
    die('ERROR: functions.php was loaded, but verify_csrf() is missing.');
}

verify_csrf();

$page = $_GET['page'] ?? 'home';
$user = current_user();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'register') {
            $name = trim($_POST['name'] ?? '');
            $email = strtolower(trim($_POST['email'] ?? ''));
            $password = $_POST['password'] ?? '';
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8) {
                throw new Exception('Enter a name, valid email and password with at least 8 characters.');
            }
            $stmt = $pdo->prepare("INSERT INTO users(name,email,password,role) VALUES(?,?,?,'customer')");
            $stmt->execute([$name,$email,password_hash($password,PASSWORD_DEFAULT)]);
            flash('Account created. You can now log in.');
            redirect('index.php?page=login');
        }
        if ($action === 'login') {
            $email = strtolower(trim($_POST['email'] ?? ''));
            $stmt = $pdo->prepare("SELECT * FROM users WHERE email=? AND active=1");
            $stmt->execute([$email]);
            $account = $stmt->fetch();
            if (!$account || !password_verify($_POST['password'] ?? '', $account['password'])) {
                throw new Exception('Invalid email or password.');
            }
            session_regenerate_id(true);
            $_SESSION['user'] = ['id'=>(int)$account['id'],'name'=>$account['name'],'email'=>$account['email'],'role'=>$account['role']];
            flash('Welcome, ' . $account['name'] . '!');
            redirect('index.php');
        }
        if ($action === 'logout') {
            $_SESSION = [];
            session_destroy();
            redirect('index.php?page=login');
        }

        require_login();
        $role = current_user()['role'];

        if ($action === 'place_order') {
            require_role(['customer']);
            $cart = $_SESSION['cart'] ?? [];
            if (!$cart) throw new Exception('Your cart is empty.');
            $pdo->beginTransaction();
            $total = 0;
            $items = [];
            foreach ($cart as $item) {
                $stmt = $pdo->prepare("SELECT * FROM products WHERE id=? AND active=1");
                $stmt->execute([(int)$item['product_id']]);
                $product = $stmt->fetch();
                if (!$product) throw new Exception('A product in your cart is no longer available.');
                $qty = max(1,min(20,(int)$item['quantity']));
                $line = (float)$product['price'] * $qty;
                $total += $line;
                $items[] = [$product,$qty,$line,$item];
            }
            $number = 'MT' . date('ymd') . strtoupper(bin2hex(random_bytes(3)));
            $stmt = $pdo->prepare("INSERT INTO orders(user_id,order_number,total,notes) VALUES(?,?,?,?)");
            $stmt->execute([current_user()['id'],$number,$total,trim($_POST['notes'] ?? '')]);
            $orderId = (int)$pdo->lastInsertId();
            $insert = $pdo->prepare("INSERT INTO order_items(order_id,product_id,product_name,quantity,unit_price,size,sugar_level,ice_level,toppings) VALUES(?,?,?,?,?,?,?,?,?)");
            foreach ($items as [$product,$qty,$line,$item]) {
                $insert->execute([$orderId,$product['id'],$product['name'],$qty,$product['price'],$item['size'],$item['sugar'],$item['ice'],$item['toppings']]);
            }
            $pdo->commit();
            unset($_SESSION['cart']);
            flash("Order $number placed! Staff will confirm it shortly.");
            redirect('index.php?page=my_orders');
        }

        if ($action === 'add_cart') {
            require_role(['customer']);
            $productId = (int)($_POST['product_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT id FROM products WHERE id=? AND active=1");
            $stmt->execute([$productId]);
            if (!$stmt->fetch()) throw new Exception('Product not found.');
            $_SESSION['cart'] ??= [];
            $_SESSION['cart'][] = [
                'product_id'=>$productId,'quantity'=>max(1,min(20,(int)($_POST['quantity'] ?? 1))),
                'size'=>$_POST['size'] ?? 'Medium','sugar'=>$_POST['sugar'] ?? '100%',
                'ice'=>$_POST['ice'] ?? 'Regular','toppings'=>trim($_POST['toppings'] ?? '')
            ];
            flash('Added to cart.');
            redirect('index.php?page=menu');
        }
        if ($action === 'remove_cart') {
            require_role(['customer']);
            $idx = (int)($_POST['idx'] ?? -1);
            if (isset($_SESSION['cart'][$idx])) array_splice($_SESSION['cart'],$idx,1);
            redirect('index.php?page=cart');
        }

        if ($action === 'update_order') {
            require_role(['staff']);
            $orderId = (int)$_POST['order_id'];
            $newStatus = $_POST['status'] ?? '';
            $allowed = ['accepted','preparing','ready','completed','cancelled'];
            if (!in_array($newStatus,$allowed,true)) throw new Exception('Invalid order status.');
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("SELECT * FROM orders WHERE id=? FOR UPDATE");
            $stmt->execute([$orderId]);
            $order = $stmt->fetch();
            if (!$order) throw new Exception('Order not found.');
            $transitions = [
                'pending' => ['accepted','cancelled'],
                'accepted' => ['preparing'],
                'preparing' => ['ready'],
                'ready' => ['completed'],
            ];
            if (!in_array($newStatus, $transitions[$order['status']] ?? [], true)) {
                throw new Exception('Invalid order transition. Follow the queue: Pending → Accepted → Preparing → Ready → Completed.');
            }
            if ($newStatus === 'accepted' && $order['status'] === 'pending') {
                $itemsStmt = $pdo->prepare("SELECT product_id,quantity FROM order_items WHERE order_id=?");
                $itemsStmt->execute([$orderId]);
                foreach ($itemsStmt->fetchAll() as $orderedItem) {
                    $recipe = $pdo->prepare("SELECT ingredient_id,quantity_needed FROM product_ingredients WHERE product_id=?");
                    $recipe->execute([$orderedItem['product_id']]);
                    foreach ($recipe->fetchAll() as $ingredient) {
                        $needed = (float)$ingredient['quantity_needed'] * (int)$orderedItem['quantity'];
                        $lock = $pdo->prepare("SELECT quantity,name FROM ingredients WHERE id=? FOR UPDATE");
                        $lock->execute([$ingredient['ingredient_id']]);
                        $stock = $lock->fetch();
                        if (!$stock || (float)$stock['quantity'] < $needed) {
                            throw new Exception('Insufficient stock for ' . ($stock['name'] ?? 'an ingredient') . '. Please restock before accepting this order.');
                        }
                        $pdo->prepare("UPDATE ingredients SET quantity=quantity-? WHERE id=?")->execute([$needed,$ingredient['ingredient_id']]);
                        log_stock($pdo,(int)$ingredient['ingredient_id'],-$needed,'Order '.$order['order_number'],$orderId);
                    }
                }
            }
            if ($order['status'] === 'cancelled' || $order['status'] === 'completed') throw new Exception('This order can no longer be changed.');
            $pdo->prepare("UPDATE orders SET status=? WHERE id=?")->execute([$newStatus,$orderId]);
            $pdo->commit();
            flash('Order status updated.');
            redirect('index.php?page=queue');
        }

        if ($action === 'stock_adjust') {
            require_role(['staff','admin']);
            $id=(int)$_POST['ingredient_id']; $qty=(float)$_POST['quantity_change'];
            if ($qty == 0) throw new Exception('Enter a non-zero stock adjustment.');
            $pdo->beginTransaction();
            $s=$pdo->prepare("SELECT quantity,name FROM ingredients WHERE id=? FOR UPDATE"); $s->execute([$id]); $ing=$s->fetch();
            if (!$ing || (float)$ing['quantity']+$qty < 0) throw new Exception('Invalid adjustment: stock cannot become negative.');
            $pdo->prepare("UPDATE ingredients SET quantity=quantity+? WHERE id=?")->execute([$qty,$id]);
            log_stock($pdo,$id,$qty,trim($_POST['reason'] ?? 'Manual stock adjustment'));
            $pdo->commit();
            flash('Inventory updated.');
            redirect('index.php?page=inventory');
        }

        if ($action === 'save_product') {
            require_role(['admin']);
            $id=(int)($_POST['id'] ?? 0); $name=trim($_POST['name'] ?? '');
            $price=(float)($_POST['price'] ?? 0);
            if ($name==='' || $price<=0) throw new Exception('Enter a product name and valid price.');
            if ($id) $pdo->prepare("UPDATE products SET name=?,description=?,price=?,active=? WHERE id=?")->execute([$name,trim($_POST['description'] ?? ''),$price,isset($_POST['active'])?1:0,$id]);
            else $pdo->prepare("INSERT INTO products(name,description,price) VALUES(?,?,?)")->execute([$name,trim($_POST['description'] ?? ''),$price]);
            flash('Product saved.');
            redirect('index.php?page=products_admin');
        }
        if ($action === 'save_user') {
            require_role(['admin']);
            $id=(int)($_POST['id'] ?? 0); $name=trim($_POST['name'] ?? '');
            $email=strtolower(trim($_POST['email'] ?? '')); $role=$_POST['role'] ?? 'customer';
            if ($name==='' || !filter_var($email,FILTER_VALIDATE_EMAIL) || !in_array($role,['customer','staff','admin'],true)) throw new Exception('Check the account details.');
            if ($id) {
                if (!empty($_POST['password'])) {
                    if (strlen($_POST['password'])<8) throw new Exception('Password must have at least 8 characters.');
                    $pdo->prepare("UPDATE users SET name=?,email=?,role=?,active=?,password=? WHERE id=?")->execute([$name,$email,$role,isset($_POST['active'])?1:0,password_hash($_POST['password'],PASSWORD_DEFAULT),$id]);
                } else {
                    $pdo->prepare("UPDATE users SET name=?,email=?,role=?,active=? WHERE id=?")->execute([$name,$email,$role,isset($_POST['active'])?1:0,$id]);
                }
            } else {
                if (strlen($_POST['password'] ?? '')<8) throw new Exception('New accounts need a password of at least 8 characters.');
                $pdo->prepare("INSERT INTO users(name,email,password,role) VALUES(?,?,?,?)")->execute([$name,$email,password_hash($_POST['password'],PASSWORD_DEFAULT),$role]);
            }
            flash('Account saved.');
            redirect('index.php?page=accounts');
        }
        throw new Exception('Unknown action.');
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash($ex->getMessage(),'danger');
        redirect('index.php?page=' . urlencode($_GET['page'] ?? 'home'));
    }
}

function page_header(string $title): void {
    $u=current_user();
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.e($title).' | Milktea House</title><link rel="stylesheet" href="assets/style.css"></head><body>';
    echo '<header class="topbar"><a class="brand" href="index.php">🧋 Milktea House</a><nav>';
    if ($u) {
        $links = match($u['role']) {
            'customer' => [['menu','Menu'],['cart','Cart'],['my_orders','My Orders']],
            'staff' => [['queue','Order Queue'],['inventory','Inventory']],
            'admin' => [['dashboard','Dashboard'],['accounts','Accounts'],['products_admin','Products'],['inventory','Inventory'],['reports','Reports']],
        };
        foreach($links as [$p,$label]) echo '<a href="index.php?page='.$p.'">'.e($label).'</a>';
        echo '<span class="user">'.e($u['name']).' · '.e(ucfirst($u['role'])).'</span><form method="post" class="inline">'.csrf_field().'<input type="hidden" name="action" value="logout"><button class="linkbtn">Log out</button></form>';
    } else {
        echo '<a href="index.php?page=login">Log in</a><a href="index.php?page=register">Register</a>';
    }
    echo '</nav></header><main class="container">';
    if (!empty($_SESSION['flash'])) { $f=$_SESSION['flash']; unset($_SESSION['flash']); echo '<div class="alert '.e($f['type']).'">'.e($f['message']).'</div>'; }
}
function page_footer(): void { echo '</main><footer>Milktea House · Local ordering system</footer></body></html>'; }

$title = ucfirst(str_replace('_',' ',$page));
page_header($title);

if ($page === 'login' || $page === 'register') {
    echo '<section class="auth card"><h1>'.($page==='login'?'Welcome back':'Create customer account').'</h1>';
    echo '<form method="post">'.csrf_field().'<input type="hidden" name="action" value="'.($page==='login'?'login':'register').'">';
    if ($page==='register') echo '<label>Full name<input name="name" required maxlength="120"></label>';
    echo '<label>Email<input type="email" name="email" required></label><label>Password<input type="password" name="password" required minlength="8"></label><button class="primary wide">'.($page==='login'?'Log in':'Create account').'</button></form>';
    echo '<p class="muted">'.($page==='login'?'New customer? <a href="index.php?page=register">Register here</a>':'Already registered? <a href="index.php?page=login">Log in</a>').'</p></section>';
} elseif (!$user) {
    echo '<section class="hero">
            <div>
                <p class="eyebrow">FRESHLY MADE · MADE FOR YOU</p>
                <h1>Your milk tea moment starts here.</h1>
                <p>Order your favorites, customize your cup and track your order.</p>
                <a class="button primary" href="index.php?page=register">Get started</a> 
                <a class="button secondary" href="index.php?page=login">Log in</a>
            </div>
            <div class="hero-cup">
                <img src="assets/unfortunately-not-a-shark.png"
                    alt="Unfortunately not a shark">
            </div>
        </section>';
    echo '<h2>Popular drinks</h2><div class="cards">';
    foreach($pdo->query("SELECT * FROM products WHERE active=1 ORDER BY id LIMIT 3") as $p) echo '<article class="card product"><div class="drink">🧋</div><h3>'.e($p['name']).'</h3><p>'.e($p['description']).'</p><strong>'.money($p['price']).'</strong></article>';
    echo '</div>';
} elseif ($page==='home' || $page==='dashboard') {
    if ($user['role']==='customer') redirect('index.php?page=menu');
    if ($user['role']==='staff') redirect('index.php?page=queue');
    require_role(['admin']);
    $counts=$pdo->query("SELECT (SELECT COUNT(*) FROM users) users,(SELECT COUNT(*) FROM orders) orders,(SELECT COUNT(*) FROM orders WHERE status='pending') pending,(SELECT COALESCE(SUM(total),0) FROM orders WHERE status IN ('accepted','preparing','ready','completed')) sales")->fetch();
    echo '<h1>Admin dashboard</h1><div class="stats"><div class="stat"><span>Accounts</span><b>'.$counts['users'].'</b></div><div class="stat"><span>Total orders</span><b>'.$counts['orders'].'</b></div><div class="stat"><span>Pending orders</span><b>'.$counts['pending'].'</b></div><div class="stat"><span>Sales (non-cancelled)</span><b>'.money($counts['sales']).'</b></div></div><div class="card"><h2>Recent orders</h2>';
    $rows=$pdo->query("SELECT o.*,u.name FROM orders o JOIN users u ON u.id=o.user_id ORDER BY o.created_at DESC LIMIT 10")->fetchAll();
    render_orders_table($rows,false);
    echo '</div>';
} elseif ($page==='menu') {
    require_role(['customer']);
    echo '<h1>Our menu</h1><p class="muted">Choose your drink and customize your cup.</p><div class="cards">';
    foreach($pdo->query("SELECT * FROM products WHERE active=1 ORDER BY name") as $p) {
        echo '<article class="card product"><div class="drink">🧋</div><h3>'.e($p['name']).'</h3><p>'.e($p['description']).'</p><strong>'.money($p['price']).'</strong><form method="post" class="options">'.csrf_field().'<input type="hidden" name="action" value="add_cart"><input type="hidden" name="product_id" value="'.$p['id'].'"><label>Quantity<input type="number" name="quantity" min="1" max="20" value="1"></label><label>Size<select name="size"><option>Medium</option><option>Large</option></select></label><label>Sugar<select name="sugar"><option>100%</option><option>75%</option><option>50%</option><option>25%</option><option>0%</option></select></label><label>Ice<select name="ice"><option>Regular</option><option>Less</option><option>Easy</option><option>No ice</option></select></label><label>Toppings<input name="toppings" placeholder="e.g. extra pearls"></label><button class="primary wide">Add to cart</button></form></article>';
    }
    echo '</div>';
} elseif ($page==='cart') {
    require_role(['customer']); $cart=$_SESSION['cart']??[]; $total=0;
    echo '<h1>Your cart</h1>';
    if (!$cart) echo '<div class="card">Your cart is empty. <a href="index.php?page=menu">Browse menu</a>.</div>';
    else {
        echo '<div class="card"><table><tr><th>Drink</th><th>Options</th><th>Qty</th><th>Subtotal</th><th></th></tr>';
        foreach($cart as $i=>$item) { $s=$pdo->prepare("SELECT * FROM products WHERE id=?");$s->execute([$item['product_id']]);$p=$s->fetch();if(!$p)continue;$sub=$p['price']*$item['quantity'];$total+=$sub;echo '<tr><td>'.e($p['name']).'</td><td>'.e($item['size']).' · '.e($item['sugar']).' sugar · '.e($item['ice']).' ice · '.e($item['toppings']).'</td><td>'.$item['quantity'].'</td><td>'.money($sub).'</td><td><form method="post">'.csrf_field().'<input type="hidden" name="action" value="remove_cart"><input type="hidden" name="idx" value="'.$i.'"><button class="danger small">Remove</button></form></td></tr>'; }
        echo '</table><h2 class="right">Total: '.money($total).'</h2><form method="post">'.csrf_field().'<input type="hidden" name="action" value="place_order"><label>Order notes (optional)<input name="notes" maxlength="255" placeholder="Special instructions"></label><button class="primary">Place order</button></form></div>';
    }
} elseif ($page==='my_orders') {
    require_role(['customer']);
    $s=$pdo->prepare("SELECT * FROM orders WHERE user_id=? ORDER BY created_at DESC");$s->execute([$user['id']]);$rows=$s->fetchAll();
    echo '<h1>My orders</h1><div class="card">'; render_orders_table($rows,true); echo '</div>';
} elseif ($page==='queue') {
    require_role(['staff']);
    $rows=$pdo->query("SELECT o.*,u.name FROM orders o JOIN users u ON u.id=o.user_id WHERE o.status NOT IN ('completed','cancelled') ORDER BY FIELD(o.status,'pending','accepted','preparing','ready'),o.created_at")->fetchAll();
    echo '<h1>Order queue</h1><p class="muted">Staff workspace · Accepting a pending order deducts its recipe ingredients from inventory.</p>';
    if(!$rows) echo '<div class="card">No active orders in the queue.</div>';
    foreach($rows as $o) {
        echo '<article class="card queue-item"><div class="between"><div><span class="order-no">'.e($o['order_number']).'</span><span class="status '.e($o['status']).'">'.e(ucfirst($o['status'])).'</span><h3>'.e($o['name']).'</h3><small>'.e($o['created_at']).'</small></div><strong>'.money($o['total']).'</strong></div>';
        $it=$pdo->prepare("SELECT * FROM order_items WHERE order_id=?");$it->execute([$o['id']]);
        foreach($it->fetchAll() as $line) echo '<p>'.(int)$line['quantity'].' × '.e($line['product_name']).' · '.e($line['size']).' · '.e($line['sugar_level']).' sugar · '.e($line['ice_level']).' ice · '.e($line['toppings']).'</p>';
        if($o['notes']) echo '<p class="muted">Note: '.e($o['notes']).'</p>';
        echo '<form method="post" class="rowform">'.csrf_field().'<input type="hidden" name="action" value="update_order"><input type="hidden" name="order_id" value="'.$o['id'].'"><select name="status">';
        foreach(['accepted'=>'Accept order (deduct stock)','preparing'=>'Preparing','ready'=>'Ready for pickup','completed'=>'Completed','cancelled'=>'Cancel'] as $v=>$label) echo '<option value="'.$v.'"'.($o['status']===$v?' selected':'').'>'.$label.'</option>';
        echo '</select><button class="primary">Update status</button></form></article>';
    }
} elseif ($page==='inventory') {
    require_role(['staff','admin']);
    $rows=$pdo->query("SELECT * FROM ingredients ORDER BY name")->fetchAll();
    echo '<h1>Inventory</h1><p class="muted">Stock is automatically deducted when staff accepts an order.</p><div class="card"><table><tr><th>Ingredient</th><th>On hand</th><th>Low-stock level</th><th>Status</th></tr>';
    foreach($rows as $r) echo '<tr><td>'.e($r['name']).'</td><td>'.number_format($r['quantity'],2).' '.e($r['unit']).'</td><td>'.number_format($r['low_stock_level'],2).' '.e($r['unit']).'</td><td>'.($r['quantity']<=$r['low_stock_level']?'<span class="status cancelled">Low stock</span>':'<span class="status completed">In stock</span>').'</td></tr>';
    echo '</table></div><div class="card"><h2>Stock adjustment / restock</h2><form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="stock_adjust"><label>Ingredient<select name="ingredient_id">';
    foreach($rows as $r) echo '<option value="'.$r['id'].'">'.e($r['name']).' ('.e($r['unit']).')</option>';
    echo '</select></label><label>Quantity change<input type="number" name="quantity_change" step="0.01" required placeholder="Positive to add, negative to remove"></label><label>Reason<input name="reason" maxlength="180" placeholder="Restock / damaged / correction"></label><button class="primary">Save adjustment</button></form></div>';
    echo '<div class="card"><h2>Recent stock movements</h2><table><tr><th>Date</th><th>Ingredient</th><th>Change</th><th>Reason</th></tr>';
    $moves=$pdo->query("SELECT sm.*,i.name,i.unit FROM stock_movements sm JOIN ingredients i ON i.id=sm.ingredient_id ORDER BY sm.created_at DESC LIMIT 30")->fetchAll();
    foreach($moves as $m) echo '<tr><td>'.e($m['created_at']).'</td><td>'.e($m['name']).'</td><td>'.number_format($m['quantity_change'],2).' '.e($m['unit']).'</td><td>'.e($m['reason']).'</td></tr>';
    echo '</table></div>';
} elseif ($page==='accounts') {
    require_role(['admin']);
    $rows=$pdo->query("SELECT * FROM users ORDER BY created_at DESC")->fetchAll();
    $editId=(int)($_GET['edit'] ?? 0); $editUser=null;
    if($editId){$es=$pdo->prepare("SELECT * FROM users WHERE id=?");$es->execute([$editId]);$editUser=$es->fetch();}
    echo '<h1>Account management</h1><div class="card"><h2>'.($editUser?'Edit account':'Create account').'</h2>'.account_form($editUser).'</div><div class="card"><h2>All accounts</h2><table><tr><th>Name</th><th>Email</th><th>Role</th><th>Active</th><th>Created</th><th>Action</th></tr>';
    foreach($rows as $r) echo '<tr><td>'.e($r['name']).'</td><td>'.e($r['email']).'</td><td>'.e($r['role']).'</td><td>'.($r['active']?'Yes':'No').'</td><td>'.e($r['created_at']).'</td><td><a href="index.php?page=accounts&edit='.$r['id'].'">Edit</a></td></tr>';
    echo '</table></div>';
} elseif ($page==='products_admin') {
    require_role(['admin']);
    echo '<h1>Product management</h1><div class="card"><h2>Add product</h2><form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="save_product"><label>Name<input name="name" required></label><label>Price (₱)<input type="number" name="price" min="1" step=".01" required></label><label class="span2">Description<input name="description"></label><button class="primary">Add product</button></form></div><div class="card"><table><tr><th>Product</th><th>Description</th><th>Price</th><th>Active</th></tr>';
    foreach($pdo->query("SELECT * FROM products ORDER BY name") as $p) echo '<tr><td>'.e($p['name']).'</td><td>'.e($p['description']).'</td><td>'.money($p['price']).'</td><td>'.($p['active']?'Yes':'No').'</td></tr>';
    echo '</table></div>';
} elseif ($page==='reports') {
    require_role(['admin']);
    $daily=$pdo->query("SELECT DATE(created_at) day,COUNT(*) orders,SUM(total) sales FROM orders WHERE status<>'cancelled' GROUP BY DATE(created_at) ORDER BY day DESC LIMIT 14")->fetchAll();
    echo '<h1>Sales reports</h1><div class="card"><table><tr><th>Date</th><th>Orders</th><th>Sales</th></tr>';
    foreach($daily as $d) echo '<tr><td>'.e($d['day']).'</td><td>'.$d['orders'].'</td><td>'.money($d['sales']).'</td></tr>';
    echo '</table></div>';
} else {
    http_response_code(404); echo '<div class="card"><h1>Page not found</h1></div>';
}
page_footer();

function render_orders_table(array $rows, bool $showItems): void {
    if (!$rows) { echo '<p>No orders yet.</p>'; return; }
    echo '<table><tr><th>Order</th>'.(isset($rows[0]['name'])?'<th>Customer</th>':'').'<th>Date</th><th>Total</th><th>Status</th></tr>';
    foreach($rows as $r) {
        echo '<tr><td>'.e($r['order_number']).'</td>'.(isset($r['name'])?'<td>'.e($r['name']).'</td>':'').'<td>'.e($r['created_at']).'</td><td>'.money($r['total']).'</td><td><span class="status '.e($r['status']).'">'.e(ucfirst($r['status'])).'</span></td></tr>';
        if($showItems) {
            global $pdo;
            $s=$pdo->prepare("SELECT * FROM order_items WHERE order_id=?");$s->execute([$r['id']]);
            foreach($s->fetchAll() as $it) echo '<tr class="subrow"><td colspan="5">↳ '.(int)$it['quantity'].' × '.e($it['product_name']).' · '.e($it['size']).' · '.e($it['sugar_level']).' sugar · '.e($it['ice_level']).' ice</td></tr>';
        }
    }
    echo '</table>';
}
function account_form(?array $account = null): string {
    $id=(int)($account['id'] ?? 0); $name=e($account['name'] ?? ''); $email=e($account['email'] ?? ''); $role=$account['role'] ?? 'customer';
    $html='<form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="save_user"><input type="hidden" name="id" value="'.$id.'"><label>Name<input name="name" value="'.$name.'" required></label><label>Email<input type="email" name="email" value="'.$email.'" required></label><label>Password<input type="password" name="password" minlength="8" '.($account?'placeholder="Leave blank to keep current password"':'required').'></label><label>Role<select name="role">';
    foreach(['customer'=>'Customer','staff'=>'Staff','admin'=>'Admin'] as $v=>$label) $html.='<option value="'.$v.'"'.($role===$v?' selected':'').'>'.$label.'</option>';
    $html.='</select></label>';
    if($account) $html.='<label class="check"><input type="checkbox" name="active" value="1"'.(!empty($account['active'])?' checked':'').'> Account active</label>';
    $html.='<button class="primary">'.($account?'Save changes':'Create account').'</button>';
    if($account) $html.='<a href="index.php?page=accounts">Cancel edit</a>';
    return $html.'</form>';
}
