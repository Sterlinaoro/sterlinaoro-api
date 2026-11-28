<?php

namespace App\Quotes;

class QuoteLeadBuilder
{
    public static function operation(string $tipo): string
    {
        return $tipo === 'compro' ? 'Acquisto' : 'Vendita';
    }

    /** Riga "Quantità/Tipologia" come la mostrano Description ed email. */
    public static function itemsLine(array $voci): string
    {
        return implode('; ', array_map(function (array $v): string {
            $line = $v['quantita'].' × '.$v['descrizione'];
            if (($v['fino_g'] ?? null) !== null) {
                $line .= ' ('.number_format((float) $v['fino_g'], 4, ',', '').' g fino)';
            }

            return $line;
        }, $voci));
    }

    /**
     * @param  array  $req  richiesta validata
     * @return array Lead nel formato dei moduli del sito
     */
    public static function build(array $req, string $email): array
    {
        $operation = self::operation($req['tipo']);

        $description = implode("\n", array_filter([
            'Operazione: '.$operation,
            ($items = self::itemsLine($req['voci'] ?? [])) !== '' ? 'Quantità/Tipologia: '.$items : '',
            ($note = trim((string) ($req['testo_libero'] ?? ''))) !== '' ? 'Note: '.$note : '',
            'Fonte: App SterlinaOro',
        ]));

        $lead = [
            'Last_Name' => $req['cognome'] ?: 'N/D',
            'First_Name' => $req['nome'] ?? '',
            'Phone' => $req['telefono'] ?? '',
            'Email' => $email,
            'City' => $req['citta'] ?? '',
            'Description' => $description,
            'Lead_Source' => config('sterlinaoro.lead_source'),
            'Tag' => [['name' => $operation], ['name' => 'App']],
        ];

        return array_filter($lead, fn ($v) => $v !== '');
    }
}
