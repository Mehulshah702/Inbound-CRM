<?php

namespace Database\Seeders;

use App\Pilot\Team;
use Illuminate\Database\Seeder;

/**
 * A blank business: nothing is preset. The only record made is the Director role, which the
 * permission system needs. Your login, company, offices, employees, products and everything else
 * are created by you (the first screen asks for your login and company name).
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        Team::bootstrapOffice();
    }
}
