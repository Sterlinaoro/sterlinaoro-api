<?php

namespace Tests\Unit;

use App\Quotes\QuoteLeadBuilder;
use Tests\TestCase;

class QuoteLeadBuilderTest extends TestCase
{
    public function test_maps_fields_like_site_forms(): void
    {
        $lead = QuoteLeadBuilder::build([
            'tipo' => 'vendo',
            'voci' => [
                ['descrizione' => 'Sterlina Nuovo Conio', 'quantita' => 2, 'fino_g' => 7.3224],
                ['descrizione' => 'Lingotto 50 g', 'quantita' => 1, 'fino_g' => null],
            ],
            'testo_libero' => 'Ho anche un anello',
            'nome' => 'Mario', 'cognome' => 'Rossi', 'telefono' => '+39 333 1234567', 'citta' => 'Roma',
        ], 'mario@example.com');

        $this->assertSame('Rossi', $lead['Last_Name']);
        $this->assertSame('Mario', $lead['First_Name']);
        $this->assertSame('+39 333 1234567', $lead['Phone']);
        $this->assertSame('mario@example.com', $lead['Email']);
        $this->assertSame('Roma', $lead['City']);
        $this->assertSame('App', $lead['Lead_Source']);
        $this->assertSame([['name' => 'Vendita'], ['name' => 'App']], $lead['Tag']);
        $this->assertSame(
            "Operazione: Vendita\n"
            ."Quantità/Tipologia: 2 × Sterlina Nuovo Conio (7,3224 g fino); 1 × Lingotto 50 g\n"
            ."Note: Ho anche un anello\n"
            .'Fonte: App SterlinaOro',
            $lead['Description']
        );
    }

    public function test_empty_lines_and_fields_are_removed(): void
    {
        $lead = QuoteLeadBuilder::build([
            'tipo' => 'compro', 'voci' => [], 'testo_libero' => null,
            'nome' => 'Anna', 'cognome' => 'Bianchi', 'telefono' => '123456', 'citta' => 'Milano',
        ], 'a@example.com');

        $this->assertSame("Operazione: Acquisto\nFonte: App SterlinaOro", $lead['Description']);
        $this->assertSame([['name' => 'Acquisto'], ['name' => 'App']], $lead['Tag']);
    }
}
