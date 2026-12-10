<?php

namespace Tests\Feature;

use App\Enums\PaymentMethod;
use App\Enums\ProductType;
use App\Enums\SaleStatus;
use App\Enums\StockMovementType;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VentaniaErpTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $seller;

    private User $inactiveUser;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        // Roda o seeder limpo de produção (cria o Admin oficial e as 8 Categorias)
        $this->seed();

        $this->admin = User::where('email', 'contato@magiados7fios.com.br')->firstOrFail();
        $this->category = Category::firstOrFail();

        // Cria personas isoladas apenas na memória do teste para validar permissões e bloqueios
        $this->seller = User::factory()->create([
            'name' => 'Vendedor Teste',
            'email' => 'vendedor@ventania.test',
            'role' => UserRole::User,
            'is_active' => true,
        ]);

        $this->inactiveUser = User::factory()->inactive()->create([
            'name' => 'Inativo Teste',
            'email' => 'inativo@ventania.test',
            'role' => UserRole::User,
        ]);
    }

    public function test_all_main_menus_and_settings_pages_load_successfully(): void
    {
        $this->get('/')->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertRedirect('/login');

        $this->actingAs($this->admin)->get('/dashboard')->assertOk();
        $this->actingAs($this->admin)->get('/sales')->assertOk();
        $this->actingAs($this->admin)->get('/products')->assertOk();
        $this->actingAs($this->admin)->get('/stock-movements')->assertOk();
        $this->actingAs($this->admin)->get('/users')->assertOk();
        $this->actingAs($this->admin)->get('/settings/profile')->assertOk();
        $this->actingAs($this->admin)->get('/settings/password')->assertOk();
        $this->actingAs($this->admin)->get('/settings/appearance')->assertOk();
    }

    public function test_authentication_audits_access_blocks_inactive_users_and_revokes_active_session(): void
    {
        // 1. Bloqueia tentativa de login de usuário inativo
        $this->post('/login', [
            'email' => $this->inactiveUser->email,
            'password' => 'password',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();

        // 2. Permite login de usuário ativo e registra evento 'login' no AuditLog
        $this->post('/login', [
            'email' => $this->seller->email,
            'password' => 'password',
        ])->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($this->seller);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->seller->id,
            'action' => 'login',
        ]);

        // 3. Se o usuário logado for desativado pelo Admin, o middleware EnsureUserIsActive o expulsa no próximo clique
        $this->seller->update(['is_active' => false]);

        $this->actingAs($this->seller->fresh())
            ->get('/dashboard')
            ->assertRedirect('/login')
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_user_authorization_crud_unique_email_and_admin_self_lockout_protection(): void
    {
        // 1. Vendedor comum é barrado (403 Forbidden) na gestão de usuários
        $this->actingAs($this->seller)->get('/users')->assertForbidden();
        $this->actingAs($this->seller)->post('/users', [])->assertForbidden();
        $this->actingAs($this->seller)->put("/users/{$this->admin->id}", [])->assertForbidden();

        // 2. Admin cria um novo operador com sucesso
        $this->actingAs($this->admin)->post('/users', [
            'name' => 'Novo Operador',
            'email' => 'novo@ventania.test',
            'password' => 'senha12345',
            'role' => UserRole::User->value,
            'is_active' => true,
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('users', ['email' => 'novo@ventania.test']);

        // 3. Bloqueia cadastro com e-mail duplicado
        $this->actingAs($this->admin)->post('/users', [
            'name' => 'Outro Operador',
            'email' => 'novo@ventania.test',
            'password' => 'senha12345',
            'role' => UserRole::User->value,
            'is_active' => true,
        ])->assertSessionHasErrors('email');

        // 4. Trava de Autoproteção: Admin não pode inativar nem rebaixar a própria conta
        $this->actingAs($this->admin)->put("/users/{$this->admin->id}", [
            'name' => $this->admin->name,
            'email' => $this->admin->email,
            'role' => UserRole::Admin->value,
            'is_active' => false,
        ])->assertSessionHasErrors('role');

        $this->actingAs($this->admin)->put("/users/{$this->admin->id}", [
            'name' => $this->admin->name,
            'email' => $this->admin->email,
            'role' => UserRole::User->value,
            'is_active' => true,
        ])->assertSessionHasErrors('role');

        $this->assertTrue($this->admin->fresh()->is_active);
        $this->assertSame(UserRole::Admin, $this->admin->fresh()->role);
    }

    public function test_profile_and_password_settings_work_cleanly(): void
    {
        // 1. Atualiza nome e e-mail na tela de Perfil sem erro de coluna email_verified_at
        $this->actingAs($this->seller)->patch('/settings/profile', [
            'name' => 'Vendedor Nome Atualizado',
            'email' => 'vendedor.novo@ventania.test',
        ])->assertSessionHasNoErrors();

        $this->assertSame('vendedor.novo@ventania.test', $this->seller->fresh()->email);

        // 2. Barra troca de senha quando a senha atual está errada
        $this->actingAs($this->seller)->put('/settings/password', [
            'current_password' => 'senha-errada',
            'password' => 'novaSenha123',
            'password_confirmation' => 'novaSenha123',
        ])->assertSessionHasErrors('current_password');

        // 3. Permite troca de senha quando a senha atual e a confirmação conferem
        $this->actingAs($this->seller)->put('/settings/password', [
            'current_password' => 'password',
            'password' => 'novaSenha123',
            'password_confirmation' => 'novaSenha123',
        ])->assertSessionHasNoErrors();
    }

    public function test_product_and_kit_catalog_rules_uniqueness_and_type_immutability(): void
    {
        // 1. Cadastra Produto Simples (mesmo enviando components vazio como o Vue faz) -> nasce com estoque 0 e PRO-00001
        $this->actingAs($this->admin)->post('/products', [
            'category_id' => $this->category->id,
            'name' => 'Incenso de Arruda',
            'type' => ProductType::Simple->value,
            'price' => 10.00,
            'min_stock' => 5,
            'is_active' => true,
            'components' => [],
        ])->assertSessionHasNoErrors();

        $incenso = Product::where('name', 'Incenso de Arruda')->firstOrFail();
        $this->assertSame('PRO-00001', $incenso->sku);
        $this->assertSame(0, $incenso->stock_quantity);

        // 2. Bloqueia nome de produto duplicado ou SKU duplicado
        $this->actingAs($this->admin)->post('/products', [
            'category_id' => $this->category->id,
            'name' => 'Incenso de Arruda',
            'sku' => 'PRO-00001',
            'type' => ProductType::Simple->value,
            'price' => 12.00,
            'min_stock' => 5,
            'is_active' => true,
        ])->assertSessionHasErrors(['name', 'sku']);

        // 3. Cadastra segundo Produto Simples (PRO-00002) e um Kit (KIT-00001) composto pelos dois
        $sabonete = Product::create([
            'category_id' => $this->category->id,
            'name' => 'Sabonete Sete Ervas',
            'type' => ProductType::Simple,
            'price' => 15.00,
            'min_stock' => 5,
            'is_active' => true,
        ]);

        $this->actingAs($this->admin)->post('/products', [
            'category_id' => $this->category->id,
            'name' => 'Kit Banho Completo',
            'type' => ProductType::Kit->value,
            'price' => 30.00,
            'min_stock' => 0,
            'is_active' => true,
            'components' => [
                ['product_id' => $incenso->id, 'quantity' => 2],
                ['product_id' => $sabonete->id, 'quantity' => 1],
            ],
        ])->assertSessionHasNoErrors();

        $kit = Product::where('name', 'Kit Banho Completo')->firstOrFail();
        $this->assertSame('KIT-00001', $kit->sku);
        $this->assertCount(2, $kit->components);

        // 4. Proíbe criar um Kit que tenha outro Kit dentro dele (evita loop infinito)
        $this->actingAs($this->admin)->post('/products', [
            'category_id' => $this->category->id,
            'name' => 'Kit Inválido',
            'type' => ProductType::Kit->value,
            'price' => 50.00,
            'min_stock' => 0,
            'is_active' => true,
            'components' => [
                ['product_id' => $kit->id, 'quantity' => 1],
            ],
        ])->assertSessionHasErrors('components.0.product_id');

        // 5. Imutabilidade de Tipo: tentar transformar um Produto Simples em Kit na edição não altera sua natureza
        $this->actingAs($this->admin)->put("/products/{$incenso->id}", [
            'category_id' => $this->category->id,
            'name' => 'Incenso de Arruda Editado',
            'sku' => 'PRO-00001',
            'type' => ProductType::Kit->value,
            'price' => 11.00,
            'min_stock' => 5,
            'is_active' => true,
            'components' => [
                ['product_id' => $sabonete->id, 'quantity' => 1],
            ],
        ]);

        $this->assertSame(ProductType::Simple, $incenso->fresh()->type);
    }

    public function test_stock_movements_kardex_atomic_rollback_and_dynamic_kit_bottleneck_calculation(): void
    {
        $incenso = Product::create([
            'category_id' => $this->category->id,
            'name' => 'Incenso Teste Estoque',
            'type' => ProductType::Simple,
            'price' => 10.00,
            'min_stock' => 5,
            'is_active' => true,
        ]);

        $sabonete = Product::create([
            'category_id' => $this->category->id,
            'name' => 'Sabonete Teste Estoque',
            'type' => ProductType::Simple,
            'price' => 15.00,
            'min_stock' => 5,
            'is_active' => true,
        ]);

        $kit = Product::create([
            'category_id' => $this->category->id,
            'name' => 'Kit Teste Gargalo',
            'type' => ProductType::Kit,
            'price' => 30.00,
            'min_stock' => 0,
            'is_active' => true,
        ]);
        $kit->components()->sync([
            $incenso->id => ['quantity' => 2],
            $sabonete->id => ['quantity' => 1],
        ]);

        // 1. Entrada em lote: +10 Incensos e +3 Sabonetes
        $this->actingAs($this->admin)->post('/stock-movements', [
            'type' => StockMovementType::In->value,
            'notes' => 'Compra NF 100',
            'items' => [
                ['product_id' => $incenso->id, 'quantity' => 10],
                ['product_id' => $sabonete->id, 'quantity' => 3],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame(10, $incenso->fresh()->stock_quantity);
        $this->assertSame(3, $sabonete->fresh()->stock_quantity);

        // Fórmula do Gargalo do Kit: min(intdiv(10, 2) = 5, intdiv(3, 1) = 3) -> deve ser 3 Kits disponíveis!
        $this->assertSame(3, $kit->fresh('components')->available_stock);

        // 2. Proíbe movimentar estoque diretamente de um Kit
        $this->actingAs($this->admin)->post('/stock-movements', [
            'type' => StockMovementType::In->value,
            'notes' => 'Tentativa de movimentar Kit',
            'items' => [
                ['product_id' => $kit->id, 'quantity' => 5],
            ],
        ])->assertSessionHasErrors('items.0.product_id');

        // 3. Atomicidade Transacional: se o item 1 tem saldo (10 >= 2), mas o item 2 não tem (3 < 50), NADA pode sair do estoque!
        $this->actingAs($this->admin)->post('/stock-movements', [
            'type' => StockMovementType::Out->value,
            'notes' => 'Saída que deve sofrer Rollback total',
            'items' => [
                ['product_id' => $incenso->id, 'quantity' => 2],
                ['product_id' => $sabonete->id, 'quantity' => 50],
            ],
        ])->assertSessionHasErrors('items');

        $this->assertSame(10, $incenso->fresh()->stock_quantity);
        $this->assertSame(3, $sabonete->fresh()->stock_quantity);
    }

    public function test_sale_state_machine_discount_validation_kit_explosion_and_immutability(): void
    {
        $incenso = Product::create([
            'category_id' => $this->category->id,
            'name' => 'Incenso Venda',
            'type' => ProductType::Simple,
            'price' => 10.00,
            'stock_quantity' => 20,
            'min_stock' => 5,
            'is_active' => true,
        ]);

        $sabonete = Product::create([
            'category_id' => $this->category->id,
            'name' => 'Sabonete Venda',
            'type' => ProductType::Simple,
            'price' => 12.00,
            'stock_quantity' => 10,
            'min_stock' => 5,
            'is_active' => true,
        ]);

        $kit = Product::create([
            'category_id' => $this->category->id,
            'name' => 'Kit Venda (2x Incenso + 1x Sabonete)',
            'type' => ProductType::Kit,
            'price' => 28.00,
            'min_stock' => 0,
            'is_active' => true,
        ]);
        $kit->components()->sync([
            $incenso->id => ['quantity' => 2],
            $sabonete->id => ['quantity' => 1],
        ]);

        // 1. Bloqueia venda com desconto maior que o subtotal dos itens
        $this->actingAs($this->admin)->post('/sales', [
            'customer_name' => 'Cliente Desconto Inválido',
            'payment_method' => PaymentMethod::Pix->value,
            'discount' => 100.00,
            'items' => [
                ['product_id' => $incenso->id, 'quantity' => 1],
            ],
        ])->assertSessionHasErrors('discount');

        // 2. Cria venda Pendente válida: 2x Incenso (R$ 20) + 1x Kit (R$ 28) - Desconto R$ 3 = Total R$ 45,00
        $this->actingAs($this->admin)->post('/sales', [
            'customer_name' => 'Maria Clara',
            'payment_method' => PaymentMethod::Pix->value,
            'discount' => 3.00,
            'notes' => 'Pedido em aberto',
            'items' => [
                ['product_id' => $incenso->id, 'quantity' => 2],
                ['product_id' => $kit->id, 'quantity' => 1],
            ],
        ])->assertSessionHasNoErrors();

        $sale = Sale::where('customer_name', 'Maria Clara')->firstOrFail();
        $this->assertSame(SaleStatus::Pending, $sale->status);
        $this->assertEquals(45.00, (float) $sale->total_amount);

        // Enquanto Pendente, o estoque físico permanece intacto (20 e 10)
        $this->assertSame(20, $incenso->fresh()->stock_quantity);
        $this->assertSame(10, $sabonete->fresh()->stock_quantity);

        // 3. Tenta concluir pedindo 15 Kits (precisaria de 30 Incensos, mas só temos 20) -> deve dar Rollback e continuar Pendente!
        $this->actingAs($this->admin)->put("/sales/{$sale->id}", [
            'customer_name' => 'Maria Clara',
            'status' => SaleStatus::Completed->value,
            'payment_method' => PaymentMethod::Pix->value,
            'discount' => 0,
            'items' => [
                ['product_id' => $kit->id, 'quantity' => 15],
            ],
        ])->assertSessionHasErrors('items');

        $this->assertSame(SaleStatus::Pending, $sale->fresh()->status);
        $this->assertSame(20, $incenso->fresh()->stock_quantity);

        // 4. Conclui a venda com 2x Incenso + 1x Kit -> baixa 4 Incensos (2 + 2) e 1 Sabonete!
        $this->actingAs($this->admin)->put("/sales/{$sale->id}", [
            'customer_name' => 'Maria Clara',
            'status' => SaleStatus::Completed->value,
            'payment_method' => PaymentMethod::Pix->value,
            'discount' => 3.00,
            'notes' => 'Concluída no balcão',
            'items' => [
                ['product_id' => $incenso->id, 'quantity' => 2],
                ['product_id' => $kit->id, 'quantity' => 1],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame(SaleStatus::Completed, $sale->fresh()->status);
        $this->assertSame(16, $incenso->fresh()->stock_quantity);
        $this->assertSame(9, $sabonete->fresh()->stock_quantity);

        // 5. Imutabilidade pós-conclusão: bloqueia qualquer tentativa de edição posterior
        $this->actingAs($this->admin)->put("/sales/{$sale->id}", [
            'customer_name' => 'Tentativa de Fraude',
            'status' => SaleStatus::Cancelled->value,
            'payment_method' => PaymentMethod::Cash->value,
            'discount' => 0,
            'items' => [
                ['product_id' => $incenso->id, 'quantity' => 1],
            ],
        ])->assertSessionHasErrors('status');

        $this->assertSame('Maria Clara', $sale->fresh()->customer_name);
    }

    public function test_all_domain_models_strictly_forbid_deletion_and_audit_log_is_immutable(): void
    {
        $product = Product::create([
            'category_id' => $this->category->id,
            'name' => 'Item Imutável',
            'type' => ProductType::Simple,
            'price' => 10.00,
            'min_stock' => 1,
            'is_active' => true,
        ]);

        $sale = Sale::create([
            'user_id' => $this->admin->id,
            'customer_name' => 'Cliente',
            'status' => SaleStatus::Pending,
            'payment_method' => PaymentMethod::Pix,
            'discount' => 0,
            'total_amount' => 10.00,
        ]);

        $movement = StockMovement::create([
            'user_id' => $this->admin->id,
            'type' => StockMovementType::In,
            'notes' => 'Lote',
        ]);

        $log = AuditLog::firstOrFail();

        foreach ([$this->admin, $product, $sale, $movement, $log] as $model) {
            try {
                $model->delete();
                $this->fail('Deveria ter lançado DomainException ao tentar deletar '.get_class($model));
            } catch (DomainException) {
                $this->assertTrue(true);
            }
        }
    }
}