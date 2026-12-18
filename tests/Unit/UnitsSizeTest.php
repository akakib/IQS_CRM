<?php

namespace Tests\Unit;

use App\Support\Units;
use PHPUnit\Framework\TestCase;

class UnitsSizeTest extends TestCase
{
    public function test_the_size_is_read_from_the_name_in_grams_or_ml(): void
    {
        $this->assertSame([500.0, 'g'], Units::sizeFromName('500g'));
        $this->assertSame([3000.0, 'g'], Units::sizeFromName(null, 'বড় আম্বার খেজুর 3kg'));
        $this->assertSame([350.0, 'g'], Units::sizeFromName('Default'.'', 'Hazelnut Cream (350 gm)'));
        $this->assertSame([600.0, 'ml'], Units::sizeFromName('Heinz Tomato Ketchup (600ml)'));
        $this->assertSame([1500.0, 'ml'], Units::sizeFromName('Oil 1.5 L'));
        $this->assertSame([2250.0, 'g'], Units::sizeFromName('Milk Powder 2,25 kg'));
        $this->assertSame([500.0, 'g'], Units::sizeFromName('খেজুর ৫০০ গ্রাম'));
        $this->assertSame([250.0, 'g'], Units::sizeFromName('250g', 'Almond 1kg')); // the variant's own size first
        $this->assertNull(Units::sizeFromName('20PCS', 'Nutmeg'));
    }

    public function test_amounts_show_in_the_big_unit_once_there_is_enough(): void
    {
        $this->assertSame('42.5 kg', Units::amount(42500));
        $this->assertSame('750 g', Units::amount(750));
        $this->assertSame('3.6 L', Units::amount(0, 3600));
        $this->assertSame('1.2 kg · 250 ml', Units::amount(1200, 250));
        $this->assertSame('-', Units::amount(0, 0));
    }

    public function test_a_size_the_product_name_already_says_is_not_written_twice(): void
    {
        // Owner 2026-12-18: "Besto Dubai Kunafa & Oreo Premium Chocolate Bar – 100g · 100g".
        $this->assertSame('Kunafa Bar – 100g', Units::itemName('Kunafa Bar – 100g', '100g'));
        $this->assertSame('Lays Crisps 100 gm', Units::itemName('Lays Crisps 100 gm', '100g')); // the same amount written another way
        $this->assertSame('Milk Powder 2.5kg', Units::itemName('Milk Powder 2.5kg', '2500 g'));
        $this->assertSame('Gift Combo Box 2', Units::itemName('Gift Combo Box 2', 'Combo')); // the same words
        $this->assertSame('Ramen – 5 Packs', Units::itemName('Ramen – 5 Packs', '5 Packs'));
        // A size the name does not say stays: another amount, another size, a word that is only part of a word.
        $this->assertSame('Honey 500g · 1kg', Units::itemName('Honey 500g', '1kg'));
        $this->assertSame('Mayonnaise – 473ml · 473g', Units::itemName('Mayonnaise – 473ml', '473g'));
        $this->assertSame('Almonds · 250g', Units::itemName('Almonds', '250g'));
        $this->assertSame('Big Box · Bi', Units::itemName('Big Box', 'Bi'));
        $this->assertSame('Dates', Units::itemName('Dates', 'Default'));
        $this->assertNull(Units::sizeToShow('Kunafa Bar – 100g', '100g'));
        $this->assertSame('10pcs', Units::sizeToShow('Ferrero', '10pcs'));
    }
}
