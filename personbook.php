-- FILE: personbook.php --
<?php
// PersonBook single-file app (English)
// Save as personbook.php
// Requirements: PHP 7.4+, PDO MySQL, uploads/ writable

// CONFIG
define('DB_HOST','127.0.0.1');
define('DB_NAME','personbook_db'); // as provided earlier
define('DB_USER','root');
define('DB_PASS',''); // set your DB password
define('UPLOAD_DIR', __DIR__ . '/uploads/'); // ensure writable
if (!is_dir(UPLOAD_DIR)) @mkdir(UPLOAD_DIR, 0755, true);

header('Content-Type: text/html; charset=utf-8');
session_start();

// PDO connection
function pdo() {
    static $pdo = null;
    if ($pdo) return $pdo;
    $dsn = "mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8mb4";
    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } catch (PDOException $e) {
        die("<h2>DB connection failed:</h2><pre>".$e->getMessage()."</pre>");
    }
    return $pdo;
}

// Simple routing for AJAX/POST
$action = $_GET['action'] ?? null;

// Helper: current user
function currentUser() {
    if (isset($_SESSION['user_id'])) {
        $stmt = pdo()->prepare("SELECT id,name,email,phone,profile_pic,created_at FROM users WHERE id = ?");
        $stmt->execute([$_SESSION['user_id']]);
        return $stmt->fetch();
    }
    return null;
}

// API endpoints
if ($action) {
    header('Content-Type: application/json; charset=utf-8');
    $pdo = pdo();

    if ($action === 'register' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        $name = trim($data['name'] ?? '');
        $email = trim($data['email'] ?? '');
        $password = $data['password'] ?? '';
        $phone = $data['phone'] ?? '';

        if (!$name || !$email || !$password) {
            echo json_encode(['status'=>'error','message'=>'Name, email and password are required']);
            exit;
        }
        // check existing
        $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ?");
        $stmt->execute([$email]);
        if ($stmt->fetch()) {
            echo json_encode(['status'=>'error','message'=>'Email already registered']);
            exit;
        }
        $pw = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("INSERT INTO users (name,email,password,phone) VALUES (?,?,?,?)");
        $stmt->execute([$name,$email,$pw,$phone]);
        $_SESSION['user_id'] = $pdo->lastInsertId();
        echo json_encode(['status'=>'ok']);
        exit;
    }

    if ($action === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        $email = trim($data['email'] ?? '');
        $password = $data['password'] ?? '';
        if (!$email || !$password) { echo json_encode(['status'=>'error','message'=>'Missing']); exit; }
        // check user table
        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();
        if ($user && password_verify($password, $user['password'])) {
            $_SESSION['user_id'] = $user['id'];
            echo json_encode(['status'=>'ok','user'=>['id'=>$user['id'],'name'=>$user['name'],'email'=>$user['email']]]);
            exit;
        }
        // check admin table (admin username/password) - admin stored as MD5 in SQL example
        $stmt = $pdo->prepare("SELECT * FROM admin WHERE username = ?");
        $stmt->execute([$email]); // allow admin login using 'admin' as username (SQL earlier used username 'admin')
        $adm = $stmt->fetch();
        if ($adm && md5($password) === $adm['password']) {
            // mark admin session (we store admin_id in session_admin_id)
            $_SESSION['admin_username'] = $adm['username'];
            echo json_encode(['status'=>'ok','admin'=>['username'=>$adm['username']]]);
            exit;
        }
        echo json_encode(['status'=>'error','message'=>'Invalid credentials']);
        exit;
    }

    if ($action === 'logout') {
        session_unset();
        session_destroy();
        echo json_encode(['status'=>'ok']);
        exit;
    }

    if ($action === 'me') {
        $u = currentUser();
        if ($u) echo json_encode(['status'=>'ok','user'=>$u]);
        else echo json_encode(['status'=>'error','message'=>'Not logged in']);
        exit;
    }

    if ($action === 'create_post' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        // expects form-data for file uploads
        if (!isset($_SESSION['user_id'])) { echo json_encode(['status'=>'error','message'=>'Login required']); exit; }
        $content = $_POST['content'] ?? '';
        $stmt = $pdo->prepare("INSERT INTO posts (user_id,content) VALUES (?,?)");
        $stmt->execute([$_SESSION['user_id'],$content]);
        $post_id = $pdo->lastInsertId();

        if (!empty($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
            $f = $_FILES['image'];
            $ext = pathinfo($f['name'], PATHINFO_EXTENSION);
            $new = uniqid('up_').'.'.$ext;
            move_uploaded_file($f['tmp_name'], UPLOAD_DIR.$new);
            $stmt = $pdo->prepare("UPDATE posts SET image = ? WHERE id = ?");
            $stmt->execute(['uploads/'.$new, $post_id]);
        }
        echo json_encode(['status'=>'ok']);
        exit;
    }

    if ($action === 'feed') {
        $page = max(1,intval($_GET['page'] ?? 1));
        $limit = 10; $offset = ($page-1)*$limit;
        $stmt = $pdo->prepare("SELECT p.*, u.name, u.profile_pic FROM posts p JOIN users u ON u.id = p.user_id ORDER BY p.created_at DESC LIMIT ? OFFSET ?");
        $stmt->execute([$limit,$offset]);
        $posts = $stmt->fetchAll();
        // attach likes count and comments count
        foreach ($posts as &$p) {
            $stm = $pdo->prepare("SELECT COUNT(*) FROM likes WHERE post_id = ?");
            $stm->execute([$p['id']]); $p['likes'] = $stm->fetchColumn();
            $stm = $pdo->prepare("SELECT COUNT(*) FROM comments WHERE post_id = ?");
            $stm->execute([$p['id']]); $p['comments'] = $stm->fetchColumn();
        }
        echo json_encode(['status'=>'ok','posts'=>$posts]);
        exit;
    }

    if ($action === 'like' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!isset($_SESSION['user_id'])) { echo json_encode(['status'=>'error']); exit; }
        $data = json_decode(file_get_contents('php://input'), true);
        $post_id = intval($data['post_id'] ?? 0);
        if (!$post_id) { echo json_encode(['status'=>'error']); exit; }
        // toggle like
        $stmt = $pdo->prepare("SELECT id FROM likes WHERE user_id=? AND post_id=?");
        $stmt->execute([$_SESSION['user_id'],$post_id]);
        $ex = $stmt->fetch();
        if ($ex) {
            $stmt = $pdo->prepare("DELETE FROM likes WHERE id = ?");
            $stmt->execute([$ex['id']]);
            echo json_encode(['status'=>'ok','action'=>'unliked']); exit;
        } else {
            $stmt = $pdo->prepare("INSERT INTO likes (post_id,user_id) VALUES (?,?)");
            $stmt->execute([$post_id,$_SESSION['user_id']]);
            echo json_encode(['status'=>'ok','action'=>'liked']); exit;
        }
    }

    if ($action === 'comment' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!isset($_SESSION['user_id'])) { echo json_encode(['status'=>'error']); exit; }
        $data = json_decode(file_get_contents('php://input'), true);
        $post_id = intval($data['post_id'] ?? 0);
        $comment = trim($data['comment'] ?? '');
        if (!$post_id || !$comment) { echo json_encode(['status'=>'error']); exit; }
        $stmt = $pdo->prepare("INSERT INTO comments (post_id,user_id,comment) VALUES (?,?,?)");
        $stmt->execute([$post_id,$_SESSION['user_id'],$comment]);
        echo json_encode(['status'=>'ok']);
        exit;
    }

    // ADMIN routes
    if ($action === 'admin_list_users') {
        if (!isset($_SESSION['admin_username'])) { echo json_encode(['status'=>'error','message'=>'Admin only']); exit; }
        $stmt = $pdo->query("SELECT id,name,email,phone,profile_pic,created_at FROM users ORDER BY id ASC");
        $users = $stmt->fetchAll();
        echo json_encode(['status'=>'ok','users'=>$users]);
        exit;
    }

    if ($action === 'admin_list_posts') {
        if (!isset($_SESSION['admin_username'])) { echo json_encode(['status'=>'error','message'=>'Admin only']); exit; }
        $stmt = $pdo->query("SELECT p.*, u.name FROM posts p JOIN users u ON u.id = p.user_id ORDER BY p.created_at DESC");
        $posts = $stmt->fetchAll();
        echo json_encode(['status'=>'ok','posts'=>$posts]);
        exit;
    }

    if ($action === 'admin_delete_post' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!isset($_SESSION['admin_username'])) { echo json_encode(['status'=>'error','message'=>'Admin only']); exit; }
        $data = json_decode(file_get_contents('php://input'), true);
        $post_id = intval($data['post_id'] ?? 0);
        if ($post_id) {
            $stmt = $pdo->prepare("DELETE FROM posts WHERE id = ?");
            $stmt->execute([$post_id]);
            echo json_encode(['status'=>'ok']);
        } else echo json_encode(['status'=>'error']);
        exit;
    }

    if ($action === 'admin_reset_password' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!isset($_SESSION['admin_username'])) { echo json_encode(['status'=>'error','message'=>'Admin only']); exit; }
        $data = json_decode(file_get_contents('php://input'), true);
        $user_id = intval($data['user_id'] ?? 0);
        $new = $data['new_password'] ?? 'Temp@123';
        if ($user_id) {
            $hash = password_hash($new, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("UPDATE users SET password = ? WHERE id = ?");
            $stmt->execute([$hash,$user_id]);
            echo json_encode(['status'=>'ok','new'=>$new]);
        } else echo json_encode(['status'=>'error']);
        exit;
    }

    echo json_encode(['status'=>'error','message'=>'Unknown action']);
    exit;
}

// If not API, render the HTML app
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>PersonBook — Single File</title>
<style>
  body{font-family:Arial,Helvetica,sans-serif;background:#f0f2f5;margin:0;color:#111}
  .top{background:#1877f2;color:#fff;padding:12px 16px;display:flex;justify-content:space-between;align-items:center}
  .brand{font-weight:700}
  .container{max-width:1000px;margin:16px auto;display:flex;gap:16px;padding:0 8px}
  .left,.right{width:25%;min-width:200px}
  .center{flex:1;min-width:360px}
  .card{background:#fff;padding:12px;border-radius:8px;margin-bottom:12px;box-shadow:0 1px 3px rgba(0,0,0,.08)}
  .btn{background:#1877f2;color:#fff;padding:8px 10px;border:none;border-radius:6px;cursor:pointer}
  .link{background:none;border:none;color:#1877f2;text-decoration:underline;cursor:pointer}
  textarea{width:100%;min-height:60px;padding:8px;border-radius:6px;border:1px solid #ddd;resize:none}
  input{padding:8px;border-radius:6px;border:1px solid #ddd;width:100%;box-sizing:border-box}
  .post{border-top:1px solid #eee;padding:10px 0}
  img.post-img{max-width:100%;display:block;margin-top:8px;border-radius:6px}
  @media(max-width:900px){.container{flex-direction:column}.left,.right{width:100%}}
</style>
</head>
<body>
  <div class="top">
    <div class="brand">PersonBook</div>
    <div id="top-actions">
      <span id="welcome"></span>
      <button id="showAuth" class="btn">Login / Register</button>
      <button id="logoutBtn" class="btn" style="display:none">Logout</button>
    </div>
  </div>

  <div class="container">
    <div class="left">
      <div class="card">
        <h4>Search</h4>
        <input id="searchInput" placeholder="Search users or posts">
        <div id="searchResults"></div>
      </div>
      <div class="card">
        <h4>Friends</h4>
        <div id="friends">(Feature: friend list not implemented in this minimal demo)</div>
      </div>
    </div>

    <div class="center">
      <div class="card" id="authCard">
        <div id="loginBox">
          <h3>Login</h3>
          <input id="loginEmail" placeholder="Email or admin username">
          <input id="loginPass" type="password" placeholder="Password">
          <div style="margin-top:8px">
            <button id="loginBtn" class="btn">Login</button>
            <button id="showRegister" class="link">Register</button>
          </div>
        </div>
        <div id="registerBox" style="display:none">
          <h3>Register</h3>
          <input id="regName" placeholder="Full name">
          <input id="regEmail" placeholder="Email">
          <input id="regPhone" placeholder="Phone (optional)">
          <input id="regPass" type="password" placeholder="Password">
          <div style="margin-top:8px">
            <button id="regBtn" class="btn">Register</button>
            <button id="showLogin" class="link">Back to Login</button>
          </div>
        </div>
      </div>

      <div class="card" id="createPostCard" style="display:none">
        <h4>Create Post</h4>
        <textarea id="postContent" placeholder="What's on your mind?"></textarea>
        <input type="file" id="postImage">
        <div style="margin-top:8px">
          <button id="postBtn" class="btn">Post</button>
        </div>
      </div>

      <div id="feed"></div>

    </div>

    <div class="right">
      <div class="card">
        <h4>Stories</h4>
        <div id="stories">(Stories demo)</div>
      </div>
      <div class="card">
        <h4>Admin</h4>
        <div id="adminPanel" style="display:none">
          <button id="adminUsers" class="link">List Users</button>
          <button id="adminPosts" class="link">List Posts</button>
        </div>
      </div>
    </div>
  </div>

<!-- Simple modal area -->
<div id="modal" style="display:none;position:fixed;left:50%;top:50%;transform:translate(-50%,-50%);background:#fff;padding:12px;border-radius:8px;box-shadow:0 4px 12px rgba(0,0,0,.2);max-height:80vh;overflow:auto;z-index:9999"></div>

<script>
// Helper to call API
async function call(action, opts = {}) {
  const url = '?action=' + encodeURIComponent(action);
  if (opts.formData) {
    const res = await fetch(url, {method: opts.method || 'POST', body: opts.formData});
    return await res.json();
  } else if (opts.body) {
    const res = await fetch(url, {method: opts.method || 'POST', body: JSON.stringify(opts.body), headers: {'Content-Type':'application/json'}});
    return await res.json();
  } else {
    const res = await fetch(url);
    return await res.json();
  }
}

async function updateMe(){
  const r = await call('me');
  if (r.status === 'ok') {
    document.getElementById('welcome').innerText = 'Welcome, ' + r.user.name;
    document.getElementById('showAuth').style.display = 'none';
    document.getElementById('logoutBtn').style.display = 'inline-block';
    document.getElementById('createPostCard').style.display = 'block';
    // Admin detection: check admin session by calling admin_list_users (if not admin it will respond error)
    const adm = await call('admin_list_users');
    if (adm.status === 'ok') {
      document.getElementById('adminPanel').style.display = 'block';
    } else {
      document.getElementById('adminPanel').style.display = 'none';
    }
  } else {
    document.getElementById('welcome').innerText = '';
    document.getElementById('showAuth').style.display = 'inline-block';
    document.getElementById('logoutBtn').style.display = 'none';
    document.getElementById('createPostCard').style.display = 'none';
  }
}

// Auth UI handlers
document.getElementById('showRegister').onclick = ()=>{ document.getElementById('loginBox').style.display='none'; document.getElementById('registerBox').style.display='block'; }
document.getElementById('showLogin').onclick = ()=>{ document.getElementById('registerBox').style.display='none'; document.getElementById('loginBox').style.display='block'; }

document.getElementById('loginBtn').onclick = async ()=>{
  const email = document.getElementById('loginEmail').value.trim();
  const pass = document.getElementById('loginPass').value;
  const r = await call('login', {method:'POST', body:{email: email, password: pass}});
  if (r.status === 'ok') {
    alert('Logged in');
    document.getElementById('authCard').style.display = 'none';
    updateMe();
    loadFeed(true);
  } else alert(r.message || 'Login failed');
};

document.getElementById('regBtn').onclick = async ()=>{
  const name = document.getElementById('regName').value.trim();
  const email = document.getElementById('regEmail').value.trim();
  const phone = document.getElementById('regPhone').value.trim();
  const pass = document.getElementById('regPass').value;
  const r = await call('register', {method:'POST', body:{name:name,email:email,phone:phone,password:pass}});
  if (r.status === 'ok') { alert('Registered and logged in'); document.getElementById('authCard').style.display = 'none'; updateMe(); loadFeed(true); }
  else alert(r.message || 'Register failed');
};

document.getElementById('logoutBtn').onclick = async ()=>{
  await call('logout');
  location.reload();
};

// create post
document.getElementById('postBtn').onclick = async ()=>{
  const content = document.getElementById('postContent').value;
  const file = document.getElementById('postImage').files[0];
  const fd = new FormData();
  fd.append('content', content);
  if (file) fd.append('image', file);
  const r = await call('create_post', {formData: fd});
  if (r.status === 'ok') { alert('Posted'); document.getElementById('postContent').value=''; loadFeed(true); }
  else alert(r.message || 'Post failed');
};

// feed
let page = 1;
async function loadFeed(reset=false) {
  if (reset) { page = 1; document.getElementById('feed').innerHTML = ''; }
  const r = await call('feed&page=' + page);
  if (r.status === 'ok') {
    for (const p of r.posts) renderPost(p);
    page++;
  }
}
function renderPost(p) {
  const div = document.createElement('div'); div.className = 'card post';
  let imgHtml = '';
  if (p.image) imgHtml = `<img class="post-img" src="${p.image}" alt="post image">`;
  div.innerHTML = `<div style="display:flex;justify-content:space-between"><strong>${escapeHtml(p.name)}</strong><small>${p.created_at}</small></div>
    <div style="margin-top:8px">${escapeHtml(p.content||'')}</div>
    ${imgHtml}
    <div style="margin-top:8px">
      <button class="link" onclick="toggleLike(${p.id}, this)">Like (${p.likes})</button>
      <button class="link" onclick="showCommentBox(this,${p.id})">Comment (${p.comments})</button>
    </div>
    <div class="comment-area"></div>`;
  document.getElementById('feed').appendChild(div);
}
function escapeHtml(s){ if(!s) return ''; return s.replace(/[&<>"]/g, c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c])); }

async function toggleLike(postId, btn) {
  const r = await call('like', {method:'POST', body:{post_id:postId}});
  if (r.status === 'ok') loadFeed(true);
}

function showCommentBox(btn, postId) {
  const area = btn.closest('.post').querySelector('.comment-area');
  area.innerHTML = `<input id="c_${postId}" placeholder="Write comment"><button class="btn" onclick="submitComment(${postId})">Send</button>`;
}
async function submitComment(postId) {
  const text = document.getElementById('c_'+postId).value;
  const r = await call('comment', {method:'POST', body:{post_id:postId, comment:text}});
  if (r.status === 'ok') { alert('Comment posted'); loadFeed(true); }
  else alert('Failed');
}

// admin UI
document.getElementById('adminUsers').onclick = async ()=>{
  const r = await call('admin_list_users');
  if (r.status === 'ok') {
    let html = '<h3>Users</h3><table style="width:100%"><tr><th>ID</th><th>Name</th><th>Email</th><th>Phone</th><th>Created</th><th>Action</th></tr>';
    for (const u of r.users) {
      html += `<tr><td>${u.id}</td><td>${escapeHtml(u.name)}</td><td>${escapeHtml(u.email)}</td><td>${escapeHtml(u.phone||'')}</td><td>${u.created_at}</td><td><button onclick="adminReset(${u.id})">Reset Pwd</button></td></tr>`;
    }
    html += '</table><button onclick="closeModal()">Close</button>';
    showModal(html);
  } else alert(r.message || 'Admin only');
};

document.getElementById('adminPosts').onclick = async ()=>{
  const r = await call('admin_list_posts');
  if (r.status === 'ok') {
    let html = '<h3>Posts</h3><table style="width:100%"><tr><th>ID</th><th>User</th><th>Content</th><th>Action</th></tr>';
    for (const p of r.posts) {
      html += `<tr><td>${p.id}</td><td>${escapeHtml(p.name)}</td><td>${escapeHtml(p.content||'')}</td><td><button onclick="adminDeletePost(${p.id})">Delete</button></td></tr>`;
    }
    html += '</table><button onclick="closeModal()">Close</button>';
    showModal(html);
  } else alert(r.message || 'Admin only');
};

async function adminDeletePost(id) {
  if (!confirm('Delete post?')) return;
  const r = await call('admin_delete_post', {method:'POST', body:{post_id:id}});
  if (r.status === 'ok') { alert('Deleted'); closeModal(); loadFeed(true); }
  else alert('Failed');
}
async function adminReset(id) {
  const pwd = prompt('Enter new temp password', 'Temp@123');
  if (!pwd) return;
  const r = await call('admin_reset_password', {method:'POST', body:{user_id:id, new_password:pwd}});
  if (r.status === 'ok') alert('Password reset to: ' + r.new);
}

function showModal(html) { document.getElementById('modal').style.display='block'; document.getElementById('modal').innerHTML = html; }
function closeModal() { document.getElementById('modal').style.display='none'; document.getElementById('modal').innerHTML = ''; }

// search
document.getElementById('searchInput').addEventListener('keypress', async (e)=>{
  if (e.key === 'Enter') {
    const q = encodeURIComponent(document.getElementById('searchInput').value);
    const r = await call('search&q='+q);
    if (r.status === 'ok') {
      let out = '<h4>Users</h4>';
      out += r.result.users.map(u=>escapeHtml(u.name)+' ('+escapeHtml(u.email)+')').join('<br>') || 'No users';
      out += '<hr><h4>Posts</h4>' + (r.result.posts.map(p=>escapeHtml(p.name)+': '+escapeHtml(p.content)).join('<br>') || 'No posts');
      document.getElementById('searchResults').innerHTML = out;
    }
  }
});

// initial load
updateMe();
loadFeed(true);
</script>
</body>
</html>