<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

session_start();
require_once __DIR__ . "/db_connect.php";

$loginError = "";
$signupError = "";
$success = "";
$activeMode = "login";

// ==============================
// LOGIN
// ==============================
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["login"])) {

    $account = trim($_POST["lEmail"] ?? "");
    $password = $_POST["lPass"] ?? "";
    $role = $_POST["login_role"] ?? "rider";

    if (!in_array($role, ["rider", "driver"], true)) {
        $role = "rider";
    }

    if (filter_var($account, FILTER_VALIDATE_EMAIL)) {
        $account = strtolower($account);
    } else {
        $account = preg_replace('/[\s-]/', '', $account);
    }

    if ($account === "" || $password === "") {
        $loginError = "Please complete all login fields.";
    } else {

        $stmt = $conn->prepare(
            "SELECT user_id, full_name, email, contact_number, password, role
             FROM users
             WHERE (email = ? OR contact_number = ?) AND role = ?
             LIMIT 1"
        );

        if (!$stmt) {
            $loginError = "Unable to process login. Please try again.";
        } else {

            $stmt->bind_param("sss", $account, $account, $role);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result && $result->num_rows === 1) {

                $user = $result->fetch_assoc();

                if (password_verify($password, $user["password"])) {

                    session_regenerate_id(true);

                    $_SESSION["user_id"] = $user["user_id"];
                    $_SESSION["user_name"] = $user["full_name"];
                    $_SESSION["user_email"] = $user["email"];
                    $_SESSION["user_phone"] = $user["contact_number"];
                    $_SESSION["user_role"] = $user["role"];

                    $stmt->close();

                    if ($user["role"] === "driver") {
                        header("Location: driver_dashboard.php");
                    } else {
                        header("Location: rider_dashboard.php");
                    }

                    exit();

                } else {
                    $loginError = "Incorrect password.";
                }

            } else {
                $loginError = "Account not found.";
            }

            $stmt->close();
        }
    }
}


// ==============================
// SIGN UP
// ==============================
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["signup"])) {

    $activeMode = "signup";

    $name = trim($_POST["sName"] ?? "");
    $email = strtolower(trim($_POST["sEmail"] ?? ""));
    $phone = preg_replace('/[\s-]/', '', $_POST["sPhone"] ?? "");
    $password = $_POST["sPass"] ?? "";
    $role = $_POST["signup_role"] ?? "rider";

    if (!in_array($role, ["rider", "driver"], true)) {
        $role = "rider";
    }

    if (
        strlen($name) < 2 ||
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        !preg_match('/^(\+?63|0)9\d{9}$/', $phone) ||
        strlen($password) < 8 ||
        !isset($_POST["terms"])
    ) {

        $signupError = "Please check your information and try again.";

    } else {

        $check = $conn->prepare(
            "SELECT user_id FROM users
             WHERE email = ? OR contact_number = ?
             LIMIT 1"
        );

        if (!$check) {
            $signupError = "Unable to check account information.";
        } else {

            $check->bind_param("ss", $email, $phone);
            $check->execute();
            $existing = $check->get_result();

            if ($existing && $existing->num_rows > 0) {

                $signupError = "Email or mobile number already registered.";

            } else {

                $baseUsername = preg_replace(
                    '/[^a-zA-Z0-9_.]/',
                    '',
                    explode('@', $email)[0]
                );

                $baseUsername = substr($baseUsername, 0, 35);

                if ($baseUsername === "") {
                    $baseUsername = "sabayuser";
                }

                $username = $baseUsername . random_int(10000, 99999);

                $hashedPassword = password_hash(
                    $password,
                    PASSWORD_DEFAULT
                );

                $stmt = $conn->prepare(
                    "INSERT INTO users
                    (full_name, username, password, contact_number, email, role)
                    VALUES (?, ?, ?, ?, ?, ?)"
                );

                if (!$stmt) {
                    $signupError = "Unable to process registration.";
                } else {

                    $stmt->bind_param(
                        "ssssss",
                        $name,
                        $username,
                        $hashedPassword,
                        $phone,
                        $email,
                        $role
                    );

                    if ($stmt->execute()) {
                        $success = "Registration successful! You can now log in.";
                        $activeMode = "login";
                    } else {
                        $signupError = "Registration failed. Please try again.";
                    }

                    $stmt->close();
                }
            }

            $check->close();
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>SABAY | Login or Sign Up</title>

<link href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:wght@600;700&family=DM+Sans:wght@400;500;600&display=swap" rel="stylesheet">

<style>
:root {
  --bg:#D9EFFD;
  --white:#fff;
  --ink:#0B2B4B;
  --muted:#4A6F8E;
  --line:#BFDDF2;
  --field:#F2F9FF;
  --blue:#0F73BA;
  --error:#B93A0B;
}

* {box-sizing:border-box}

body {
  margin:0;
  min-height:100vh;
  display:grid;
  place-items:center;
  padding:20px;
  background:var(--bg);
  color:var(--ink);
  font-family:"DM Sans",sans-serif;
}

.card {
  position:relative;
  width:min(940px,100%);
  height:720px;
  background:white;
  border-radius:28px;
  overflow:hidden;
  box-shadow:0 30px 70px -30px rgba(15,115,186,.45);
}

.pane {
  position:absolute;
  top:0;
  width:50%;
  height:100%;
  padding:45px 52px;
  display:flex;
  flex-direction:column;
  justify-content:center;
  overflow-y:auto;
  transition:opacity .3s;
}

.login {left:0}
.signup {left:50%}

.card[data-mode="login"] .signup,
.card[data-mode="signup"] .login {
  opacity:0;
  visibility:hidden;
  pointer-events:none;
}

h1 {
  font:700 32px "Bricolage Grotesque",sans-serif;
  margin:0 0 8px;
}

.sub {
  color:var(--muted);
  margin:0 0 20px;
}

.role {
  display:grid;
  grid-template-columns:1fr 1fr;
  gap:8px;
  padding:5px;
  margin-bottom:20px;
  background:var(--field);
  border:1.5px solid var(--line);
  border-radius:16px;
}

.role-btn {
  display:flex;
  align-items:center;
  justify-content:center;
  gap:8px;
  height:44px;
  border:0;
  border-radius:11px;
  background:transparent;
  color:var(--muted);
  font:600 15px "DM Sans",sans-serif;
  cursor:pointer;
  transition:background .2s,color .2s,box-shadow .2s;
}

.role-btn svg {
  width:20px;
  height:20px;
  flex:none;
}

.role-btn:hover {color:var(--ink)}

.role-btn[aria-checked="true"] {
  background:var(--blue);
  color:white;
  box-shadow:0 6px 14px -6px rgba(15,115,186,.7);
}

.role-btn:focus-visible {
  outline:3px solid rgba(15,115,186,.35);
  outline-offset:2px;
}

.field {margin-bottom:15px}

label {
  display:block;
  font-size:14px;
  font-weight:600;
  margin-bottom:7px;
}

input[type="text"],
input[type="email"],
input[type="password"] {
  width:100%;
  height:48px;
  padding:0 14px;
  border:1.5px solid var(--line);
  border-radius:14px;
  background:var(--field);
  color:var(--ink);
  font:inherit;
  outline:none;
}

input:focus {
  border-color:var(--blue);
  box-shadow:0 0 0 3px rgba(15,115,186,.12);
}

.input {position:relative}

.toggle {
  position:absolute;
  right:8px;
  top:6px;
  height:36px;
  border:0;
  background:none;
  color:var(--blue);
  font-weight:600;
  cursor:pointer;
}

.err {
  color:var(--error);
  font-size:12px;
  margin:5px 0 0;
}

.row {
  display:flex;
  justify-content:space-between;
  align-items:center;
  gap:10px;
  margin:5px 0 20px;
}

.check {
  display:flex;
  align-items:center;
  gap:7px;
  color:var(--muted);
  font-size:13px;
  font-weight:400;
}

.check input {accent-color:var(--blue)}

.link {
  border:0;
  padding:0;
  background:none;
  color:var(--blue);
  font-weight:600;
  cursor:pointer;
  text-decoration:underline;
}

.btn {
  width:100%;
  height:50px;
  border:0;
  border-radius:14px;
  background:var(--blue);
  color:white;
  font:600 16px "DM Sans",sans-serif;
  cursor:pointer;
}

.btn:hover {filter:brightness(1.08)}

.status {
  color:#0E7A4F;
  font-size:13px;
  min-height:20px;
}

.meter {
  display:flex;
  gap:4px;
  margin-top:8px;
}

.meter span {
  flex:1;
  height:5px;
  background:var(--line);
  border-radius:5px;
}

.meter-label {
  font-size:12px;
  color:var(--muted);
}

.sky {
  position:absolute;
  top:0;
  left:50%;
  width:50%;
  height:100%;
  padding:42px;
  overflow:hidden;
  z-index:2;
  background:linear-gradient(180deg,#4FB2F0,#DDF1FF);
  color:var(--ink);
  transition:left .7s cubic-bezier(.7,0,.2,1);
}

.card[data-mode="signup"] .sky {left:0}

.sun {
  position:absolute;
  width:190px;
  height:190px;
  right:-45px;
  top:130px;
  border-radius:50%;
  background:#FFF3B8;
  opacity:.8;
  filter:blur(2px);
}

.cloud {
  position:absolute;
  width:150px;
  height:48px;
  background:white;
  border-radius:50px;
  opacity:.9;
  animation:cloudMove 35s linear infinite;
}

.cloud:before,.cloud:after {
  content:"";
  position:absolute;
  background:white;
  border-radius:50%;
}

.cloud:before {
  width:65px;
  height:65px;
  left:25px;
  bottom:10px;
}

.cloud:after {
  width:75px;
  height:75px;
  right:20px;
  bottom:5px;
}

.c1 {top:23%;left:-30%}
.c2 {top:50%;left:-40%;animation-duration:50s}
.c3 {top:70%;left:-25%;animation-duration:42s}

@keyframes cloudMove {
  to {transform:translateX(650px)}
}

.brand {
  position:relative;
  z-index:3;
  font:700 25px "Bricolage Grotesque",sans-serif;
  color:var(--ink);
}

.brand span {color:white}

.sky-copy {
  position:absolute;
  z-index:3;
  top:52%;
  left:42px;
  right:30px;
  transform:translateY(-50%);
}

.sky-copy h2 {
  font:700 clamp(27px,3.5vw,40px)/1.1 "Bricolage Grotesque",sans-serif;
  margin:0 0 14px;
}

.sky-copy p {
  max-width:330px;
  line-height:1.6;
  margin-bottom:22px;
}

.ghost {
  padding:12px 26px;
  border:2px solid var(--ink);
  border-radius:30px;
  background:transparent;
  color:var(--ink);
  font-weight:600;
  cursor:pointer;
}

.copy-signup {display:none}
.card[data-mode="signup"] .copy-login {display:none}
.card[data-mode="signup"] .copy-signup {display:block}

.road {
  position:absolute;
  bottom:0;
  left:0;
  width:100%;
  height:48px;
  background:#0B2B4B;
  z-index:1;
}

.road:after {
  content:"";
  position:absolute;
  top:21px;
  left:0;
  width:200%;
  height:4px;
  background:repeating-linear-gradient(90deg,white 0 28px,transparent 28px 55px);
  animation:roadMove .6s linear infinite;
}

@keyframes roadMove {
  to {transform:translateX(-55px)}
}

.motorcycle {
  position:absolute;
  z-index:3;
  width:230px;
  height:auto;
  left:20%;
  bottom:32px;
  object-fit:contain;
  animation:ride 4s ease-in-out infinite;
}

@keyframes ride {
  0% {transform:translateX(-35px) translateY(0)}
  50% {transform:translateX(35px) translateY(-4px)}
  100% {transform:translateX(-35px) translateY(0)}
}

.chip {
  position:absolute;
  z-index:4;
  bottom:130px;
  left:32%;
  background:white;
  padding:8px 16px;
  border-radius:25px;
  font-size:13px;
  font-weight:600;
  box-shadow:0 8px 20px rgba(8,39,68,.15);
}

.switch-mobile {display:none}

@media(max-width:780px) {
  body {padding:12px}

  .card {
    height:auto;
    min-height:650px;
    overflow:hidden;
  }

  .sky {
    position:relative;
    left:0!important;
    width:100%;
    height:210px;
    padding:25px;
  }

  .brand {font-size:22px}
  .sky-copy {display:none}

  .sun {
    width:110px;
    height:110px;
    top:35px;
  }

  .motorcycle {
    width:155px;
    left:30%;
    bottom:25px;
  }

  .chip {
    left:auto;
    right:15px;
    bottom:100px;
    font-size:11px;
  }

  .road {height:30px}
  .road:after {top:13px}

  .pane {
    position:relative;
    left:0;
    width:100%;
    height:auto;
    padding:30px 25px;
  }

  .card[data-mode="login"] .signup,
  .card[data-mode="signup"] .login {
    display:none;
  }

  .switch-mobile {
    display:block;
    text-align:center;
    color:var(--muted);
    font-size:13px;
    margin-top:18px;
  }
}

@media(prefers-reduced-motion:reduce) {
  *,*:before,*:after {
    animation:none!important;
    transition:none!important;
  }
}
</style>
</head>

<body>

<main class="card" id="card"
      data-mode="<?= htmlspecialchars($activeMode) ?>"
      data-role="rider">

  <section class="pane login">
    <h1>Welcome back</h1>
    <p class="sub" data-sub="login">Log in to book your next ride.</p>

    <div class="role" role="radiogroup" aria-label="I want to log in as">
      <button type="button" class="role-btn" role="radio" aria-checked="true" data-role="rider">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="7" r="4"/><path d="M4 21v-1a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v1"/></svg>
        Rider
      </button>
      <button type="button" class="role-btn" role="radio" aria-checked="false" data-role="driver">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="5.5" cy="17.5" r="3.5"/><circle cx="18.5" cy="17.5" r="3.5"/><path d="M9 17.5h6l-3-7h-3"/><path d="M15 6h3l1.5 5"/></svg>
        Driver
      </button>
    </div>

    <form id="loginForm" method="POST" action="">
      <input type="hidden" name="login_role" id="loginRole" value="rider">

      <?php if ($loginError): ?>
        <p class="err"><?= htmlspecialchars($loginError) ?></p>
      <?php endif; ?>

      <?php if ($success): ?>
        <p class="status"><?= htmlspecialchars($success) ?></p>
      <?php endif; ?>

      <div class="field">
        <label for="lEmail">Mobile number or email</label>
        <input type="text" id="lEmail" name="lEmail" placeholder="0917 123 4567" autocomplete="username" required>
        <p class="err" id="lEmailErr"></p>
      </div>

      <div class="field">
        <label for="lPass">Password</label>
        <div class="input">
          <input type="password" id="lPass" name="lPass" placeholder="Your password" autocomplete="current-password" required>
          <button type="button" class="toggle" data-target="lPass">Show</button>
        </div>
        <p class="err" id="lPassErr"></p>
      </div>

      <div class="row">
        <label class="check">
          <input type="checkbox"> Keep me logged in
        </label>
        <button type="button" class="link" id="forgot">Forgot password?</button>
      </div>

      <button class="btn" type="submit" name="login" id="loginBtn">Log in as Rider</button>
      <p class="status" id="lStatus"></p>
    </form>

    <p class="switch-mobile">
      New here?
      <button class="link" type="button" data-go="signup">Create an account</button>
    </p>
  </section>

  <section class="pane signup">
    <h1>Create your account</h1>
    <p class="sub" data-sub="signup">Sign up and ride SABAY in under a minute.</p>

    <div class="role" role="radiogroup" aria-label="I want to sign up as">
      <button type="button" class="role-btn" role="radio" aria-checked="true" data-role="rider">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="7" r="4"/><path d="M4 21v-1a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v1"/></svg>
        Rider
      </button>
      <button type="button" class="role-btn" role="radio" aria-checked="false" data-role="driver">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="5.5" cy="17.5" r="3.5"/><circle cx="18.5" cy="17.5" r="3.5"/><path d="M9 17.5h6l-3-7h-3"/><path d="M15 6h3l1.5 5"/></svg>
        Driver
      </button>
    </div>

    <form id="signupForm" method="POST" action="">
      <input type="hidden" name="signup_role" id="signupRole" value="rider">

      <?php if ($signupError): ?>
        <p class="err"><?= htmlspecialchars($signupError) ?></p>
      <?php endif; ?>

      <div class="field">
        <label for="sName">Full name</label>
        <input type="text" id="sName" name="sName" placeholder="Your full name" required>
        <p class="err" id="sNameErr"></p>
      </div>

      <div class="field">
        <label for="sEmail">Email</label>
        <input type="email" id="sEmail" name="sEmail" placeholder="you@example.com" required>
        <p class="err" id="sEmailErr"></p>
      </div>

      <div class="field">
        <label for="sPhone">Mobile number</label>
        <input type="text" id="sPhone" name="sPhone" placeholder="0917 123 4567" inputmode="tel" required>
        <p class="err" id="sPhoneErr"></p>
      </div>

      <div class="field">
        <label for="sPass">Password</label>
        <div class="input">
          <input type="password" id="sPass" name="sPass" placeholder="At least 8 characters" required>
          <button type="button" class="toggle" data-target="sPass">Show</button>
        </div>

        <div class="meter">
          <span></span><span></span><span></span><span></span>
        </div>
        <p class="meter-label" id="meterLabel">Use 8+ characters with a number and symbol.</p>
        <p class="err" id="sPassErr"></p>
      </div>

      <label class="check" style="margin-bottom:15px">
        <input type="checkbox" id="terms" name="terms" value="1" required>
        I agree to the Terms and Privacy Policy.
      </label>
      <p class="err" id="termsErr"></p>

      <button class="btn" type="submit" name="signup" id="signupBtn">Create Rider account</button>
      <p class="status" id="sStatus"></p>
    </form>

    <p class="switch-mobile">
      Already have an account?
      <button class="link" type="button" data-go="login">Log in</button>
    </p>
  </section>

  <aside class="sky">
    <div class="sun"></div>
    <div class="cloud c1"></div>
    <div class="cloud c2"></div>
    <div class="cloud c3"></div>

    <div class="brand">SABAY<span> .</span></div>

    <div class="sky-copy">
      <div class="copy-login">
        <h2>Tara, sabay na tayo.</h2>
        <p>New to SABAY? Sign up and book your first ride in minutes.</p>
        <button class="ghost" type="button" data-go="signup">Sign up</button>
      </div>

      <div class="copy-signup">
        <h2>Kumusta! Good to see you.</h2>
        <p>Already riding with us? Log in to book your next trip.</p>
        <button class="ghost" type="button" data-go="login">Log in</button>
      </div>
    </div>

    <div class="chip" id="chip"></div>

    <img src="motorcycle.png" alt="SABAY motorcycle rider" class="motorcycle">

    <div class="road"></div>
  </aside>

</main>

<script>
const $ = id => document.getElementById(id);
const card = $("card");

const emailRe = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
const phoneRe = /^(\+?63|0)9\d{9}$/;

const ROLES = {
  rider: {
    label: "Rider",
    loginSub: "Log in to book your next ride.",
    signupSub: "Sign up and ride SABAY in under a minute.",
    dashboard: "rider_dashboard.php",
    chip: "Book your next ride"
  },
  driver: {
    label: "Driver",
    loginSub: "Log in to start accepting rides.",
    signupSub: "Sign up and start earning with SABAY.",
    dashboard: "driver_dashboard.php",
    chip: "New ride request nearby"
  }
};

function setRole(role) {
  if (!ROLES[role]) role = "rider";

  const r = ROLES[role];

  card.dataset.role = role;

  $("loginRole").value = role;
  $("signupRole").value = role;

  document.querySelectorAll(".role-btn").forEach(btn => {
    btn.setAttribute(
      "aria-checked",
      btn.dataset.role === role ? "true" : "false"
    );
  });

  document.querySelector('[data-sub="login"]').textContent = r.loginSub;
  document.querySelector('[data-sub="signup"]').textContent = r.signupSub;
  $("loginBtn").textContent = "Log in as " + r.label;
  $("signupBtn").textContent = "Create " + r.label + " account";
  $("chip").textContent = r.chip;
}

document.querySelectorAll(".role-btn").forEach(btn => {
  btn.addEventListener("click", () => setRole(btn.dataset.role));

  btn.addEventListener("keydown", e => {
    if (!["ArrowLeft", "ArrowRight", "ArrowUp", "ArrowDown"].includes(e.key)) return;

    e.preventDefault();

    const next = card.dataset.role === "rider" ? "driver" : "rider";

    setRole(next);
    btn.parentElement.querySelector('[data-role="' + next + '"]').focus();
  });
});

function setMode(mode) {
  card.dataset.mode = mode;

  $("lStatus").textContent = "";
  $("sStatus").textContent = "";

  document.title = mode === "login"
    ? "SABAY | Login"
    : "SABAY | Sign Up";

  history.replaceState(null, "", "#" + mode);
}

document.querySelectorAll("[data-go]").forEach(button => {
  button.addEventListener("click", () => {
    setMode(button.dataset.go);
  });
});

setMode(<?= json_encode($activeMode) ?>);

setRole(<?= json_encode(
    $_POST["signup_role"] ??
    $_POST["login_role"] ??
    "rider"
) ?>);

document.querySelectorAll(".toggle").forEach(button => {
  button.addEventListener("click", () => {
    const input = $(button.dataset.target);
    const show = input.type === "password";

    input.type = show ? "text" : "password";
    button.textContent = show ? "Hide" : "Show";
  });
});

function validate(input, error, message) {
  error.textContent = message;

  if (input) {
    input.setAttribute("aria-invalid", message ? "true" : "false");
  }

  return !message;
}

// CLIENT-SIDE LOGIN VALIDATION
$("loginForm").addEventListener("submit", event => {

  const account = $("lEmail");
  const password = $("lPass");
  const value = account.value.trim();

  const validAccount = validate(
    account,
    $("lEmailErr"),
    emailRe.test(value) || phoneRe.test(value.replace(/[\s-]/g, ""))
      ? ""
      : "Enter a valid email or PH mobile number."
  );

  const validPassword = validate(
    password,
    $("lPassErr"),
    password.value ? "" : "Enter your password."
  );

  if (!validAccount || !validPassword) {
    event.preventDefault();
  }
});

// PASSWORD STRENGTH METER
const bars = document.querySelectorAll(".meter span");

$("sPass").addEventListener("input", event => {

  const password = event.target.value;
  let score = 0;

  if (password.length >= 8) score++;
  if (/[A-Z]/.test(password) && /[a-z]/.test(password)) score++;
  if (/\d/.test(password)) score++;
  if (/[^A-Za-z0-9]/.test(password)) score++;

  const colors = ["#E5603A", "#E8A33A", "#4FB2F0", "#2BB673"];

  bars.forEach((bar, index) => {
    bar.style.background = index < score
      ? colors[score - 1]
      : "#BFDDF2";
  });

  $("meterLabel").textContent = password
    ? ["Too short", "Weak", "Okay", "Good", "Strong"][score]
    : "Use 8+ characters with a number and symbol.";
});

// CLIENT-SIDE SIGNUP VALIDATION
$("signupForm").addEventListener("submit", event => {

  const name = $("sName");
  const email = $("sEmail");
  const phone = $("sPhone");
  const password = $("sPass");

  const results = [

    validate(
      name,
      $("sNameErr"),
      name.value.trim().length >= 2
        ? ""
        : "Enter your full name."
    ),

    validate(
      email,
      $("sEmailErr"),
      emailRe.test(email.value.trim())
        ? ""
        : "Enter a valid email address."
    ),

    validate(
      phone,
      $("sPhoneErr"),
      phoneRe.test(phone.value.replace(/[\s-]/g, ""))
        ? ""
        : "Enter a valid PH mobile number."
    ),

    validate(
      password,
      $("sPassErr"),
      password.value.length >= 8
        ? ""
        : "Password must have at least 8 characters."
    ),

    validate(
      null,
      $("termsErr"),
      $("terms").checked
        ? ""
        : "Please accept the Terms and Privacy Policy."
    )

  ];

  if (!results.every(Boolean)) {
    event.preventDefault();
  }
});

$("forgot").addEventListener("click", () => {
  $("lStatus").textContent =
    "Enter your email address to request a password reset.";
});
</script>

</body>
</html>