<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Cancella il tuo account – SterlinaOro</title>
    <style>
        body { font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; line-height: 1.5; margin: 0; padding: 1rem; background: #faf8f3; color: #222; }
        main { max-width: 32rem; margin: 0 auto; }
        h1 { font-size: 1.4rem; }
        label { display: block; margin: 1rem 0 .25rem; font-weight: 600; }
        input[type=email], input[type=text] { width: 100%; box-sizing: border-box; padding: .7rem; font-size: 1rem; border: 1px solid #888; border-radius: 6px; }
        button { margin-top: 1rem; padding: .8rem 1.2rem; font-size: 1rem; border: 0; border-radius: 6px; background: #8a6d1d; color: #fff; }
        .msg { padding: .7rem; border-radius: 6px; background: #eef5e9; }
        .err { padding: .7rem; border-radius: 6px; background: #fbe9e7; }
        .note { font-size: .9rem; color: #555; }
    </style>
</head>
<body>
<main>
    <h1>Cancella il tuo account</h1>
    <p class="note">Questa pagina cancella il tuo account dell'app SterlinaOro – Portafoglio oro (email e richieste collegate). Le monete del tuo portafoglio non sono mai state sui nostri server: restano solo sul tuo telefono. Il codice anonimo dell'app e le soglie degli avvisi non sono collegati al tuo account: si cancellano dall'app (Impostazioni → Cancella account) oppure da soli dopo 180 giorni senza uso.</p>

    @isset($message)
        <p class="msg" role="status">{{ $message }}</p>
    @endisset
    @isset($error)
        <p class="err" role="alert">{{ $error }}</p>
    @endisset

    @if ($step === 'email')
        <form method="post" action="{{ route('account-deletion.code') }}">
            @csrf
            <label for="email">Indirizzo email dell'account</label>
            <input id="email" name="email" type="email" autocomplete="email" required maxlength="254">
            <button type="submit">Invia il codice</button>
        </form>
    @elseif ($step === 'code')
        <form method="post" action="{{ route('account-deletion.confirm') }}">
            @csrf
            <input type="hidden" name="email" value="{{ $email }}">
            <label for="codice">Codice a 6 cifre ricevuto per email</label>
            <input id="codice" name="codice" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required>
            <p class="note">Confermando, l'account viene cancellato in modo definitivo.</p>
            <button type="submit">Cancella il mio account</button>
        </form>
    @endif
</main>
</body>
</html>
