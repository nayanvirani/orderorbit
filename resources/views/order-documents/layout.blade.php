<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">
@yield('head')
<title>{{ $text['guest_title'] }} · {{ $shopName }}</title>
<style>
  *{box-sizing:border-box}
  body{margin:0;background:#f5f5f5;color:#1a1a1a;font:15px/1.55 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif}
  header{background:#fff;border-bottom:1px solid #e5e5e5;padding:16px 20px;font-weight:700;font-size:17px;text-align:center}
  main{max-width:560px;margin:28px auto;padding:0 16px}
  .card{background:#fff;border:1px solid #e5e5e5;border-radius:12px;padding:22px}
  h1{font-size:21px;margin:0 0 4px}.sub{color:#6b6b6b;margin:0 0 18px;font-size:14px}
  label{display:grid;gap:5px;font-weight:600;font-size:14px;margin-bottom:14px}
  input{font:inherit;padding:11px 12px;border:1px solid #c9c9c9;border-radius:8px;width:100%}
  input:focus{outline:2px solid #1a1a1a;outline-offset:1px}
  .code{letter-spacing:.35em;font-size:22px;text-align:center}
  button,.btn{font:inherit;font-weight:600;border:1px solid #1a1a1a;background:#1a1a1a;color:#fff;border-radius:8px;padding:11px 18px;cursor:pointer;text-decoration:none;display:inline-block}
  .btn.light,button.light{background:#fff;color:#1a1a1a}
  button.link{background:none;border:0;color:#1a1a1a;text-decoration:underline;padding:0;font-weight:400}
  button[disabled]{opacity:.5;cursor:default}
  .steps{display:flex;gap:6px;margin:0 0 18px;font-size:13px;color:#707070;list-style:none;padding:0}
  .steps li{flex:1;border-top:3px solid #e3e3e3;padding-top:6px}.steps li.on{border-color:#1a1a1a;color:#1a1a1a;font-weight:600}.steps li.ok{border-color:#1a1a1a}
  .msg{border-radius:8px;padding:10px 12px;margin:0 0 16px;font-size:14px}
  .msg.bad{background:#fff4f4;border:1px solid #f1c4c4;color:#8a1f1f}.msg.info{background:#f2f7ff;border:1px solid #c9dbf7;color:#1d3f73}
  .item{display:flex;gap:12px;padding:14px 0;border-top:1px solid #eee}.item:first-of-type{border-top:0}
  .item img{width:52px;height:52px;border-radius:8px;object-fit:cover;background:#f2f2f2;flex:none}
  .file{display:flex;align-items:center;gap:10px;border:1px solid #e8e8e8;border-radius:8px;padding:9px 10px;margin-top:8px}
  .file .nm{flex:1;min-width:0}.file b{display:block;font-size:14px}.file span{font-size:12.5px;color:#707070}
  .file .btn{padding:7px 12px;font-size:13px;background:#fff;color:#1a1a1a}
  .empty{border:1px dashed #d6d6d6;color:#707070;border-radius:8px;padding:9px 10px;margin-top:8px;font-size:14px}
  .muted{color:#6b6b6b;font-size:13px}
  .row{display:flex;justify-content:space-between;align-items:flex-start;gap:12px}
</style>
</head>
<body>
<header>{{ $shopName }}</header>
<main>@yield('main')</main>
</body>
</html>
