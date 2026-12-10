<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\Category;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    /**
     * Popula o banco de dados apenas com o Administrador principal e as Categorias oficiais.
     */
    public function run(): void
    {
        // 1. Conta principal de Administrador (Idempotente pelo e-mail)
        User::firstOrCreate(
            ['email' => 'contato@magiados7fios.com.br'],
            [
                'name' => 'Administrador',
                'password' => 'password',
                'role' => UserRole::Admin,
                'is_active' => true,
            ],
        );

        // 2. Categorias fixas do catálogo (Idempotente via slug único)
        $categories = [
            'Vestuários',
            'Pedras',
            'Guias',
            'Ervas',
            'Sabonetes',
            'Perfumes',
            'Incensos',
            'Acessórios',
        ];

        foreach ($categories as $name) {
            Category::firstOrCreate(
                ['slug' => Str::slug($name)],
                ['name' => $name],
            );
        }
    }
}