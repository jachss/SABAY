<?php

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Sabay – Log in or sign up</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:wght@600;700&family=DM+Sans:wght@400;500;600&display=swap" rel="stylesheet">
<style>
:root{
  --bg:#D9EFFD; --card:#FFFFFF; --ink:#0B2B4B; --muted:#4A6F8E; --line:#BFDDF2;
  --field:#F2F9FF; --accent:#0F73BA; --accent-ink:#FFFFFF; --error:#B93A0B; --ok:#0E7A4F;
  --sky-top:#4FB2F0; --sky-bottom:#DDF1FF; --cloud:#FFFFFF; --sun:#FFF3B8; --sky-ink:#082744;
  box-sizing:border-box;
  padding-top:env(safe-area-inset-top,0px); padding-bottom:env(safe-area-inset-bottom,0px);
}
@media (prefers-color-scheme: dark){
  :root:not([data-theme="light"]){
    --bg:#061726; --card:#0B2540; --ink:#E7F4FF; --muted:#9DBBD4; --line:#1D4468;
    --field:#0F2F4F; --accent:#5CBCF7; --accent-ink:#06223B; --error:#FF9A72; --ok:#6EE0A8;
    --sky-top:#1B6FB0; --sky-bottom:#69B9EE; --cloud:#E8F5FF; --sun:#CFE9FF; --sky-ink:#F4FAFF;
  }
}
:root[data-theme="dark"]{
  --bg:#061726; --card:#0B2540; --ink:#E7F4FF; --muted:#9DBBD4; --line:#1D4468;
  --field:#0F2F4F; --accent:#5CBCF7; --accent-ink:#06223B; --error:#FF9A72; --ok:#6EE0A8;
  --sky-top:#1B6FB0; --sky-bottom:#69B9EE; --cloud:#E8F5FF; --sun:#CFE9FF; --sky-ink:#F4FAFF;
}
html{scroll-padding-top:env(safe-area-inset-top,0px)}
*,*::before,*::after{box-sizing:border-box}
body{
  margin:0; min-height:100vh; display:grid; place-items:center; padding:24px 16px;
  background:var(--bg); color:var(--ink); font:400 16px/1.5 "DM Sans",system-ui,sans-serif;
}
.card{
  position:relative; width:min(940px,100%); height:720px; overflow:hidden; border-radius:28px;
  background:var(--card); box-shadow:0 30px 70px -30px rgba(15,115,186,.45);
}
.pane{
  position:absolute; top:0; width:50%; height:100%; padding:44px 52px; overflow-y:auto;
  display:flex; flex-direction:column; justify-content:center;
  transition:opacity .4s ease .25s, visibility 0s linear .25s;
}
.pane.login{left:0}
.pane.signup{left:50%}
.card[data-mode="login"] .pane.signup,
.card[data-mode="signup"] .pane.login{opacity:0; visibility:hidden; transition:opacity .2s ease, visibility 0s linear .2s}

/* sky panel: the one memorable element */
.sky{
  position:absolute; top:0; left:50%; width:50%; height:100%; z-index:2; overflow:hidden;
  background:linear-gradient(180deg,var(--sky-top) 0%,var(--sky-bottom) 100%);
  color:var(--sky-ink); padding:44px 44px; display:flex; flex-direction:column; justify-content:space-between;
  transition:left .7s cubic-bezier(.7,0,.2,1);
}
.card[data-mode="signup"] .sky{left:0}
.sun{position:absolute; width:190px; height:190px; border-radius:50%; right:-50px; top:150px; background:var(--sun); opacity:.75; filter:blur(2px)}
.cloud{position:absolute; left:-30%; opacity:.92; animation:drift linear infinite}
.cloud svg{display:block; fill:var(--cloud)}
.c1{top:26%; width:170px; animation-duration:60s}
.c2{top:52%; width:240px; animation-duration:90s; animation-delay:-35s; opacity:.7}
.c3{top:72%; width:140px; animation-duration:70s; animation-delay:-12s}
@keyframes drift{to{transform:translateX(560px)}}
.brand{position:relative; font:700 22px "Bricolage Grotesque",sans-serif; display:flex; align-items:center; gap:10px}
.brand i{width:30px; height:20px; display:block; background:var(--cloud); border-radius:20px 20px 12px 12px; position:relative}
.brand i::before{content:""; position:absolute; left:6px; top:-8px; width:14px; height:14px; border-radius:50%; background:var(--cloud)}
.sky-copy{position:relative}
.sky-copy h2{font:700 clamp(28px,3.6vw,40px)/1.08 "Bricolage Grotesque",sans-serif; letter-spacing:-.02em; margin:0 0 12px}
.sky-copy p{margin:0 0 22px; max-width:30ch; font-size:16px}
.ghost{
  font:600 15px "DM Sans",sans-serif; color:var(--sky-ink); background:transparent;
  border:2px solid currentColor; border-radius:999px; padding:10px 22px; cursor:pointer;
}
.ghost:hover{background:rgba(255,255,255,.28)}
.copy-signup{display:none}
.sky{padding-bottom:150px}
.road{position:absolute; left:0; right:0; bottom:0; height:110px; pointer-events:none}
.road::before{content:""; position:absolute; left:0; right:0; bottom:0; height:40px; background:#0B2B4B}
.road::after{content:""; position:absolute; left:0; right:0; bottom:18px; height:3px; background:repeating-linear-gradient(90deg,#fff 0 22px,transparent 22px 44px); background-size:44px 3px; animation:road .5s linear infinite}
@keyframes road{to{background-position:-44px 0}}
.moto{position:absolute; left:34%; bottom:36px; width:92px; color:var(--sky-ink); animation:bob .6s ease-in-out infinite alternate}
@keyframes bob{to{transform:translateY(-2px)}}
.chip{position:absolute; left:calc(34% - 14px); bottom:100px; background:var(--card); color:var(--ink); font:600 13px "DM Sans",sans-serif; padding:6px 12px; border-radius:999px; box-shadow:0 8px 20px -8px rgba(8,39,68,.5)}
.card[data-mode="signup"] .copy-login{display:none}
.card[data-mode="signup"] .copy-signup{display:block}

/* forms */
h1{font:700 32px/1.1 "Bricolage Grotesque",sans-serif; letter-spacing:-.02em; margin:0 0 6px}
.sub{margin:0 0 26px; color:var(--muted)}
.field{margin-bottom:16px}
label{display:block; font-weight:600; font-size:14px; margin-bottom:6px}
.input{position:relative}
input[type=text],input[type=email],input[type=password]{
  width:100%; height:48px; padding:0 14px; font:inherit; color:var(--ink);
  background:var(--field); border:1.5px solid var(--line); border-radius:14px; outline:none;
  transition:border-color .15s, box-shadow .15s;
}
input::placeholder{color:var(--muted); opacity:.7}
input:focus-visible{border-color:var(--accent); box-shadow:0 0 0 4px color-mix(in srgb,var(--accent) 25%,transparent)}
input[aria-invalid="true"]{border-color:var(--error)}
.toggle{
  position:absolute; right:6px; top:6px; height:36px; padding:0 12px; border:0; border-radius:10px;
  background:transparent; color:var(--accent); font:600 13px "DM Sans",sans-serif; cursor:pointer;
}
.toggle:focus-visible,.link:focus-visible,.ghost:focus-visible,.btn:focus-visible{outline:3px solid var(--accent); outline-offset:2px}
.err{color:var(--error); font-size:13px; margin:6px 0 0; min-height:0}
.row{display:flex; justify-content:space-between; align-items:center; margin:2px 0 20px; font-size:14px}
.check{display:flex; gap:8px; align-items:flex-start; font-weight:400; font-size:14px; color:var(--muted)}
.check input{margin-top:3px; accent-color:var(--accent); width:16px; height:16px}
.link{background:none; border:0; padding:0; color:var(--accent); font:600 14px "DM Sans",sans-serif; cursor:pointer; text-decoration:underline; text-underline-offset:3px}
.btn{
  width:100%; height:50px; border:0; border-radius:14px; cursor:pointer;
  background:var(--accent); color:var(--accent-ink); font:600 16px "DM Sans",sans-serif;
  transition:transform .12s, filter .15s;
}
.btn:hover{filter:brightness(1.07)} .btn:active{transform:scale(.985)}
.meter{display:flex; gap:4px; margin-top:8px}
.meter span{flex:1; height:5px; border-radius:3px; background:var(--line); transition:background .2s}
.meter-label{font-size:13px; color:var(--muted); margin:6px 0 0}
.status{margin:14px 0 0; font-size:14px; color:var(--ok); min-height:21px}
.switch-mobile{display:none}

@media (max-width:780px){
  body{place-items:start center}
  .card{height:auto; overflow:visible}
  .sky{position:relative; left:0!important; width:100%; height:150px; padding:22px 28px; border-radius:28px 28px 0 0; transition:none}
  .sky-copy,.chip{display:none}
  .sun{top:20px; width:110px; height:110px}
  .pane{position:relative; width:100%; left:0; padding:30px 28px 34px; transition:none}
  .card[data-mode="login"] .pane.signup,.card[data-mode="signup"] .pane.login{display:none}
  .switch-mobile{display:block; margin-top:18px; text-align:center; color:var(--muted); font-size:14px}
}
@media (prefers-reduced-motion:reduce){
  .cloud{animation:none; left:10%} .sky{transition:none} .road::after,.moto{animation:none}
}
</style>
</head>
<body>
<main class="card" id="card" data-mode="login">

  <section class="pane login" id="paneLogin" aria-label="Log in">
    <h1>Welcome back</h1>
    <p class="sub">Log in to book your next ride.</p>
    <form id="loginForm" novalidate>
      <div class="field">
        <label for="lEmail">Mobile number or email</label>
        <input type="text" id="lEmail" placeholder="0917 123 4567" autocomplete="username">
        <p class="err" id="lEmailErr" role="alert"></p>
      </div>
      <div class="field">
        <label for="lPass">Password</label>
        <div class="input">
          <input type="password" id="lPass" placeholder="Your password" autocomplete="current-password">
          <button type="button" class="toggle" data-target="lPass" aria-label="Show password">Show</button>
        </div>
        <p class="err" id="lPassErr" role="alert"></p>
      </div>
      <div class="row">
        <label class="check"><input type="checkbox"> Keep me logged in</label>
        <button type="button" class="link" id="forgot">Forgot password?</button>
      </div>
      <button class="btn" type="submit">Log in</button>
      <p class="status" id="lStatus" role="status"></p>
    </form>
    <p class="switch-mobile">New here? <button type="button" class="link" data-go="signup">Create an account</button></p>
  </section>

  <section class="pane signup" id="paneSignup" aria-label="Sign up">
    <h1>Create your account</h1>
    <p class="sub">Sign up and ride sabay in under a minute.</p>
    <form id="signupForm" novalidate>
      <div class="field">
        <label for="sName">Full name</label>
        <input type="text" id="sName" placeholder="Alex Rivera" autocomplete="name">
        <p class="err" id="sNameErr" role="alert"></p>
      </div>
      <div class="field">
        <label for="sEmail">Email</label>
        <input type="email" id="sEmail" placeholder="you@example.com" autocomplete="email">
        <p class="err" id="sEmailErr" role="alert"></p>
      </div>
      <div class="field">
        <label for="sPhone">Mobile number</label>
        <input type="text" id="sPhone" placeholder="0917 123 4567" autocomplete="tel" inputmode="tel">
        <p class="err" id="sPhoneErr" role="alert"></p>
      </div>
      <div class="field">
        <label for="sPass">Password</label>
        <div class="input">
          <input type="password" id="sPass" placeholder="At least 8 characters" autocomplete="new-password">
          <button type="button" class="toggle" data-target="sPass" aria-label="Show password">Show</button>
        </div>
        <div class="meter" aria-hidden="true"><span></span><span></span><span></span><span></span></div>
        <p class="meter-label" id="meterLabel">Use 8+ characters with a number and a symbol.</p>
        <p class="err" id="sPassErr" role="alert"></p>
      </div>
      <label class="check" style="margin-bottom:18px"><input type="checkbox" id="terms"> I agree to the Terms and Privacy Policy.</label>
      <p class="err" id="termsErr" role="alert" style="margin:-10px 0 14px"></p>
      <button class="btn" type="submit">Create account</button>
      <p class="status" id="sStatus" role="status"></p>
    </form>
    <p class="switch-mobile">Already have an account? <button type="button" class="link" data-go="login">Log in</button></p>
  </section>

  <aside class="sky" aria-hidden="false">
    <div class="sun"></div>
    <div class="cloud c1"><svg viewBox="0 0 120 50"><path d="M25 50a20 20 0 0 1-2-40 28 28 0 0 1 52-6 24 24 0 0 1 36 22 14 14 0 0 1-4 24z"/></svg></div>
    <div class="cloud c2"><svg viewBox="0 0 120 50"><path d="M25 50a20 20 0 0 1-2-40 28 28 0 0 1 52-6 24 24 0 0 1 36 22 14 14 0 0 1-4 24z"/></svg></div>
    <div class="cloud c3"><svg viewBox="0 0 120 50"><path d="M25 50a20 20 0 0 1-2-40 28 28 0 0 1 52-6 24 24 0 0 1 36 22 14 14 0 0 1-4 24z"/></svg></div>
    <div class="brand"><i></i>Sabay</div>
    <div class="chip">Rider arrives in 3 min</div>
    <svg class="moto" viewBox="0 0 90 58" aria-hidden="true"><g fill="none" stroke="currentColor" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"><circle cx="16" cy="44" r="10"/><circle cx="74" cy="44" r="10"/><path d="M16 44l14-18h22l10 18M52 26l-4-9h-9M62 44l5-20h8"/><path d="M34 26l6-12 8 2M26 26l2-10"/></g><circle cx="42" cy="6" r="6" fill="currentColor"/><circle cx="28" cy="10" r="5" fill="currentColor"/></svg>
    <div class="road"></div>
    <div class="sky-copy">
      <div class="copy-login">
        <h2>Tara, sabay na tayo.</h2>
        <p>New to Sabay? Sign up and book your first ride in minutes.</p>
        <button class="ghost" type="button" data-go="signup">Sign up</button>
      </div>
      <div class="copy-signup">
        <h2>Kumusta! Good to see you.</h2>
        <p>Already riding with us? Log in to book your next trip.</p>
        <button class="ghost" type="button" data-go="login">Log in</button>
      </div>
    </div>
  </aside>
</main>

<script>
const card = document.getElementById('card');
const $ = id => document.getElementById(id);
const emailRe = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
const phoneRe = /^(\+?63|0)9\d{9}$/;

function setMode(mode, focus){
  card.dataset.mode = mode;
  $('paneLogin').inert = mode !== 'login';
  $('paneSignup').inert = mode !== 'signup';
  document.title = mode === 'login' ? 'Sabay – Log in' : 'Sabay – Sign up';
  try{ history.replaceState(null,'', '#'+mode); }catch(e){}
  if(focus) setTimeout(()=> $(mode==='login'?'lEmail':'sName').focus(), 450);
}
document.querySelectorAll('[data-go]').forEach(b => b.addEventListener('click', () => setMode(b.dataset.go, true)));
setMode(location.hash === '#signup' ? 'signup' : 'login', false);

document.querySelectorAll('.toggle').forEach(b => b.addEventListener('click', () => {
  const i = $(b.dataset.target), show = i.type === 'password';
  i.type = show ? 'text' : 'password';
  b.textContent = show ? 'Hide' : 'Show';
  b.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
}));

function fail(input, errEl, msg){
  errEl.textContent = msg;
  if(input) input.setAttribute('aria-invalid', msg ? 'true' : 'false');
  return !msg;
}

// Password strength
const bars = document.querySelectorAll('.meter span');
const labels = ['Too short','Weak','Okay','Good','Strong'];
const colors = ['var(--line)','#E5603A','#E8A33A','#4FB2F0','#2BB673'];
function score(p){
  let s = 0;
  if(p.length >= 8) s++;
  if(/[A-Z]/.test(p) && /[a-z]/.test(p)) s++;
  if(/\d/.test(p)) s++;
  if(/[^A-Za-z0-9]/.test(p)) s++;
  return p.length ? s : 0;
}
$('sPass').addEventListener('input', e => {
  const p = e.target.value, s = score(p);
  bars.forEach((b,i) => b.style.background = i < s ? colors[s] : 'var(--line)');
  $('meterLabel').textContent = p ? 'Password strength: ' + labels[s].toLowerCase() : 'Use 8+ characters with a number and a symbol.';
});

$('loginForm').addEventListener('submit', e => {
  e.preventDefault();
  const em = $('lEmail'), pw = $('lPass');
  const v = em.value.trim().replace(/[\s-]/g,'');
  const a = fail(em, $('lEmailErr'), (emailRe.test(v) || phoneRe.test(v)) ? '' : 'Enter a PH mobile number like 0917 123 4567, or a valid email.');
  const b = fail(pw, $('lPassErr'), pw.value ? '' : 'Enter your password.');
  $('lStatus').textContent = '';
  if(a && b) $('lStatus').textContent = 'Logged in. This is a demo, so nothing was sent.';
});

$('signupForm').addEventListener('submit', e => {
  e.preventDefault();
  const n = $('sName'), em = $('sEmail'), pw = $('sPass');
  const ok = [
    fail(n, $('sNameErr'), n.value.trim().length >= 2 ? '' : 'Enter your full name.'),
    fail(em, $('sEmailErr'), emailRe.test(em.value.trim()) ? '' : 'Enter a valid email, like you@example.com.'),
    fail($('sPhone'), $('sPhoneErr'), phoneRe.test($('sPhone').value.replace(/[\s-]/g,'')) ? '' : 'Enter a PH mobile number like 0917 123 4567.'),
    fail(pw, $('sPassErr'), pw.value.length >= 8 ? '' : 'Use at least 8 characters.'),
    fail(null, $('termsErr'), $('terms').checked ? '' : 'Accept the Terms to continue.')
  ];
  $('sStatus').textContent = '';
  if(ok.every(Boolean)) $('sStatus').textContent = 'Account created. This is a demo, so nothing was sent.';
});

$('forgot').addEventListener('click', () => {
  $('lStatus').textContent = 'Enter your email above and we’d send a reset link. (Demo only.)';
});
</script>
</body>
</html>
