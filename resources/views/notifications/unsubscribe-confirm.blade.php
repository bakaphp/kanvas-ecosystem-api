<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Unsubscribe</title>
</head>
<body style="font-family: sans-serif; text-align: center; padding: 48px 16px;">
    <h1>Unsubscribe from marketing email?</h1>
    <p>Account and transactional messages are not affected.</p>
    <form method="post" action="{{ $action }}">
        <input type="hidden" name="List-Unsubscribe" value="One-Click">
        <button type="submit" style="font-size: 16px; padding: 12px 24px; cursor: pointer;">Unsubscribe</button>
    </form>
</body>
</html>
