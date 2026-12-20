<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>@yield('title') · FansAPI</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f6f7fa;color:#192638;font:15px/1.5 system-ui,sans-serif}
header{background:#14283d;color:white}nav,main{max-width:1180px;padding:0 24px;margin:auto}nav,.bar,.inline{display:flex;align-items:center;gap:14px}
nav,.bar{justify-content:space-between}nav{height:68px}nav a{font-size:21px;letter-spacing:-.7px;color:white;font-weight:750}
nav span{color:#5ce1c3}a{text-decoration:none;color:#056766;font-weight:600}a:hover{text-decoration:underline}
main{padding-top:48px;padding-bottom:50px}h1{font-size:32px;line-height:1.15;letter-spacing:-1px;margin:12px 0}
p,small,th{color:#56667a}small{display:block}button,input{font:inherit;border:1px solid #ccd4df;border-radius:8px;padding:10px 14px}
input{min-width:0;background:white;flex:1}button{background:#09695e;color:white;font-weight:600;border-color:transparent;cursor:pointer}
button:hover{background:#07564d}nav button{background:transparent;border-color:#587087;padding:6px 12px;font-size:13px}
.box{background:white;border:1px solid #dde3ea;border-radius:14px;margin:24px 0;overflow:auto;box-shadow:0 3px 8px #13243d04}
.pad{padding:24px}.login{max-width:420px;margin:6vh auto;padding:32px}.login input,.login button{display:block;width:100%;margin:6px 0 18px}
table{width:100%;border-collapse:collapse;font-size:14px;white-space:nowrap}td,th{text-align:left;padding:17px 18px;border-bottom:1px solid #edf0f4}
th{background:#fbfcfe;font-weight:500;font-size:13px}tr:last-child td{border:0}.tag{display:inline-block;background:#e8eef5;color:#41536b;border-radius:18px;padding:4px 11px;font-size:13px;font-weight:600}
.failed,.error{color:#a53631;background:#ffedeb}.running{background:#e2eeff;color:#225aae}.succeeded,.notice{background:#dcf6ef;color:#036756}.queued{background:#fff3d4;color:#855918}
.notice,.error{padding:12px 16px;border-radius:8px;margin:14px 0}.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(125px,1fr));gap:18px}
.stats strong{display:block;font-size:25px}nav .inline{font-size:13px}time{font-variant-numeric:tabular-nums}
@media(max-width:750px){.bar{align-items:stretch;flex-direction:column}main{padding:24px 14px}nav small,nav .email{display:none}.inline{gap:7px}h1{font-size:26px}}
</style></head>
<body><header><nav><a href="/">Fans<span>API</span></a>
@auth<form class="inline" method="post" action="/logout">@csrf<span class="email">{{ auth()->user()->email }}</span><button>Sign out</button></form>@endauth
</nav></header><main>
@if ($errors->any())<div class="error" role="alert">{{ $errors->first() }}</div>@endif
@if(session('notice'))<div class="notice" role="status">{{ session('notice') }}</div>@endif
@yield('content')</main></body></html>
