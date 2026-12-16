<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            AdminSeeder::class,
            UserLevelSeeder::class,
            SettingSeeder::class,
            NotificationTemplateSeeder::class,
            CertumReviewNotificationTemplateSeeder::class,
        ]);
    }
}
