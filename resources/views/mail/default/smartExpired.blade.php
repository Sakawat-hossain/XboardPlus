<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<title>{{$name ?? 'XboardPlus'}} - 订阅已过期</title>
</head>
<body style="margin:0;padding:0;background-color:#f4f4f5;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Arial,sans-serif;">
<table width="100%" cellpadding="0" cellspacing="0" style="padding:32px 16px;">
<tr><td align="center">
<table width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;background:#ffffff;border-radius:12px;border:1px solid #e4e4e7;padding:36px;">
    <tr><td style="font-size:20px;font-weight:700;color:#b91c1c;padding-bottom:12px;">您的订阅已过期</td></tr>
    <tr><td style="font-size:15px;color:#52525b;line-height:1.7;padding-bottom:16px;">您的套餐 <strong>{{$plan_name ?? '原订阅'}}</strong> 已于 <strong>{{$expired_at ?? '-'}}</strong> 过期。</td></tr>
    @if(!empty($replacement_plan))<tr><td style="font-size:14px;color:#52525b;line-height:1.7;padding-bottom:16px;">当前原套餐暂不可直接续费，推荐选购：<strong>{{$replacement_plan}}</strong>。</td></tr>@endif
    <tr><td style="padding-top:8px;">
        <a href="{{$renewal_url ?? ($url ?? '#')}}" style="display:inline-block;background:#18181b;color:#ffffff;font-size:14px;font-weight:600;text-decoration:none;padding:12px 24px;border-radius:8px;">立即恢复订阅</a>
        @if(!empty($support_url))<a href="{{$support_url}}" style="display:inline-block;margin-left:10px;color:#18181b;font-size:14px;text-decoration:underline;">联系客服</a>@endif
    </td></tr>
</table>
</td></tr>
</table>
</body>
</html>
