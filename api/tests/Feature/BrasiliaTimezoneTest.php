<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\SessionStatus;
use App\Enums\UserRole;
use App\Models\AppSession;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Table;
use App\Models\User;
use App\Services\Print\PrintService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Fuso fixo do sistema: horário de Brasília. O jantar (21h–23h59) é o horário
 * em que UTC já virou o dia — é ali que um fuso errado aparece.
 */
class BrasiliaTimezoneTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $restaurant;

    private User $manager;

    private Product $product;

    private Table $table;

    protected function setUp(): void
    {
        parent::setUp();

        $this->restaurant = Restaurant::factory()->create();
        $this->manager    = User::factory()->forRestaurant($this->restaurant)->create(['role' => UserRole::MANAGER]);
        $category         = Category::factory()->for($this->restaurant)->create();
        $this->product    = Product::create(['restaurant_id' => $this->restaurant->id, 'category_id' => $category->id, 'name' => 'Moqueca', 'price' => 80]);
        $this->table      = Table::create(['restaurant_id' => $this->restaurant->id, 'number' => 1, 'qr_code_token' => (string) Str::uuid()]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(string $brasilia): void
    {
        Carbon::setTestNow(Carbon::parse($brasilia, 'America/Sao_Paulo'));
    }

    private function order(): Order
    {
        $session = AppSession::create([
            'restaurant_id' => $this->restaurant->id,
            'table_id'      => $this->table->id,
            'user_id'       => $this->manager->id,
            'session_token' => (string) Str::uuid(),
            'status'        => SessionStatus::ACTIVE,
        ]);
        $order = Order::create([
            'restaurant_id' => $this->restaurant->id,
            'session_id'    => $session->id,
            'table_id'      => $this->table->id,
            'user_id'       => $this->manager->id,
            'status'        => OrderStatus::CONFIRMADO,
            'confirmed_at'  => now(),
        ]);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 80]);

        return $order;
    }

    public function test_sistema_roda_no_horario_de_brasilia(): void
    {
        $this->assertSame('America/Sao_Paulo', config('app.timezone'));
        $this->assertSame('-03:00', config('database.connections.mariadb.timezone'));
        $this->assertSame('-03:00', config('database.connections.mysql.timezone'));
    }

    public function test_pedido_do_jantar_conta_no_dia_certo(): void
    {
        $this->at('2026-10-20 22:30');
        $this->order();

        $this->actingAs($this->manager)->getJson('/api/admin/reports/today')
            ->assertOk()
            ->assertJsonPath('date', '2026-10-20')
            ->assertJsonPath('orders.total', 1)
            ->assertJsonPath('revenue', 80);

        $this->actingAs($this->manager)->getJson('/api/admin/reports/period?start=2026-10-20&end=2026-10-20')
            ->assertOk()
            ->assertJsonPath('total_orders', 1)
            ->assertJsonPath('daily.0.date', '2026-10-20');
    }

    public function test_ticket_sai_com_a_hora_de_brasilia_e_numeracao_zera_a_meia_noite(): void
    {
        $print = app(PrintService::class);

        $this->at('2026-10-20 22:30');
        $first = $this->order();
        $this->at('2026-10-20 23:50');
        $second = $this->order();

        $payload = $print->buildPayload($first->fresh());
        $this->assertSame('20/10/2026 22:30', $payload['created_at']);
        $this->assertSame('0002', $print->buildPayload($second->fresh())['order_seq']);

        $this->at('2026-10-21 00:10');
        $this->assertSame('0001', $print->buildPayload($this->order()->fresh())['order_seq']);
    }
}
