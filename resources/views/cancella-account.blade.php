<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Cancella il tuo account – SterlinaOro</title>
    <link rel="stylesheet" href="/pagina.css">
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
        <form method="post" action="{{ route('account-deletion.code', [], false) }}">
            @csrf
            <label for="email">Indirizzo email dell'account</label>
            <input id="email" name="email" type="email" autocomplete="email" required maxlength="254">
            <button type="submit">Invia il codice</button>
        </form>
    @elseif ($step === 'code')
        <form method="post" action="{{ route('account-deletion.confirm', [], false) }}">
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
