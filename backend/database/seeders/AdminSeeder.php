<?php

namespace Database\Seeders;

use App\Models\Admin;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class AdminSeeder extends Seeder
{
    /**
     * Seed the admins table.
     *
     * 本地开发与测试沿用固定口令 123456 便于调试；其余环境（生产）不创建可被猜到的默认口令，
     * 改用随机口令——安装脚本随后会用 admin:reset-password 设置真实口令，手工 seed 后同样需要执行该命令。
     */
    public function run(): void
    {
        if (Admin::count() !== 0) {
            return;
        }

        if (app()->environment(['local', 'testing'])) {
            Admin::create(['username' => 'admin', 'password' => '123456']);

            return;
        }

        Admin::create(['username' => 'admin', 'password' => Str::password(32)]);
        $this->command?->warn('已为 admin 生成随机初始口令，请执行 php artisan admin:reset-password admin <新口令> 设置后再登录。');
    }
}
