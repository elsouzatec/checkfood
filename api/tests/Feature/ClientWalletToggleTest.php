<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AppSession;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Table;
use App\Models\User;
use App\Services\Print\PrintService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Carteira digital liga/desliga por restaurante (admin) e localização exata
 * da entrega (GPS do aparelho) repassada ao entregador.
 *
 * Invariantes: carteira desligada = sem cadastro/login/conta/entrega, e o
 * cliente entra na mesa só pelo telefone; o token da mesa nunca abre a conta,
 * nem depois que o restaurante religa a carteira.
 */
class ClientWalletToggleTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '84988887777';

    private const PASSWORD = 'senha-forte-123';

    private Restaurant $restaurant;

    private Table $table;

    private Product $prato;

    private User $manager;

    private User $cashier;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->restaurant = Restaurant::factory()->create([
            'slug'               => 'casa-a',
            'delivery_enabled'   => true,
            'delivery_fee'       => 5,
            'delivery_min_order' => 0,
        ]);

        $this->table = Table::create(['restaurant_id' => $this->restaurant->id, 'number' => 1, 'qr_code_token' => (string) Str::uuid()]);

        $categoria   = Category::factory()->for($this->restaurant)->create();
        $this->prato = Product::create(['restaurant_id' => $this->restaurant->id, 'category_id' => $categoria->id, 'name' => 'Moqueca', 'price' => 50]);

        $this->manager = User::factory()->forRestaurant($this->restaurant)->create(['role' => UserRole::MANAGER]);
        $this->cashier = User::factory()->forRestaurant($this->restaurant)->create(['role' => UserRole::CASHIER]);

        $this->token = $this->postJson('/api/client/register', [
            'restaurant_slug' => 'casa-a',
            'name'            => 'Ana',
            'phone'           => self::PHONE,
            'password'        => self::PASSWORD,
            'accept_terms'    => true,
        ])->assertCreated()->json('token');
    }

    // ─── Helpers ────────────────────────────────────────────

    private function as(?string $token = null): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token ?? $this->token);
    }

    private function asStaff(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => ''])->actingAs($user);
    }

    private function guest(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => '']);
    }

    private function setWallet(bool $enabled): void
    {
        $this->asStaff($this->manager)
            ->putJson('/api/admin/restaurant', ['wallet_enabled' => $enabled])
            ->assertOk()
            ->assertJsonPath('restaurant.wallet_enabled', $enabled);
    }

    private function deliveryPayload(array $location = null): array
    {
        return [
            'fulfillment'    => 'delivery',
            'items'          => [['product_id' => $this->prato->id, 'quantity' => 1]],
            'address'        => ['street' => 'Rua A', 'number' => '10', 'district' => 'Centro'],
            'location'       => $location,
            'payment_method' => 'dinheiro',
        ];
    }

    // ─── Carteira desligada ─────────────────────────────────

    public function test_admin_liga_e_desliga_a_carteira_e_o_app_fica_sabendo(): void
    {
        $this->assertTrue($this->restaurant->fresh()->walletEnabled(), 'ligada por padrão');

        $this->setWallet(false);

        $this->guest()->getJson('/api/restaurants/by-slug/casa-a')->assertOk()
            ->assertJsonPath('restaurant.wallet_enabled', false);
        $this->guest()->getJson('/api/restaurants/by-table/' . $this->table->qr_code_token)->assertOk()
            ->assertJsonPath('restaurant.wallet_enabled', false)
            ->assertJsonPath('restaurant.slug', 'casa-a');
        $this->guest()->getJson('/api/restaurants/by-table/' . Str::uuid())->assertNotFound();

        // Entrega depende da carteira (só quem tem conta pede entrega).
        $this->assertFalse($this->restaurant->fresh()->deliveryConfig()['enabled']);
    }

    public function test_carteira_desligada_bloqueia_cadastro_login_e_conta(): void
    {
        $this->setWallet(false);

        $this->guest()->postJson('/api/client/register', [
            'restaurant_slug' => 'casa-a',
            'name'            => 'Bia',
            'phone'           => '84977776666',
            'password'        => self::PASSWORD,
            'accept_terms'    => true,
        ])->assertForbidden()->assertJsonPath('wallet_disabled', true);

        $this->guest()->postJson('/api/client/login', ['phone' => self::PHONE, 'password' => self::PASSWORD, 'restaurant_slug' => 'casa-a'])
            ->assertForbidden()->assertJsonPath('wallet_disabled', true);

        // Sem restaurante: senha certa, mas a única conta é de um restaurante sem carteira.
        $this->guest()->postJson('/api/client/login', ['phone' => self::PHONE, 'password' => self::PASSWORD])
            ->assertForbidden()->assertJsonPath('wallet_disabled', true);
        // Senha errada continua "inválidos" (não revela nada).
        $this->guest()->postJson('/api/client/login', ['phone' => self::PHONE, 'password' => 'errada-123'])
            ->assertUnauthorized();

        // Conta já logada: tudo da conta fica bloqueado, inclusive a entrega.
        $this->as()->getJson('/api/client/me')->assertForbidden()->assertJsonPath('wallet_disabled', true);
        $this->as()->getJson('/api/client/orders')->assertForbidden();
        $this->as()->postJson('/api/client/tables/link', ['table_token' => $this->table->qr_code_token])->assertForbidden();
        $this->as()->postJson('/api/client/delivery-orders', $this->deliveryPayload())->assertForbidden();
        $this->assertSame(0, AppSession::delivery()->count());
    }

    public function test_carteira_desligada_dono_da_conta_entra_na_mesa_pelo_telefone(): void
    {
        // Ligada: telefone com conta exige senha.
        $this->guest()->postJson('/api/sessions', ['table_token' => $this->table->qr_code_token, 'phone' => self::PHONE])
            ->assertStatus(409)->assertJsonPath('requires_login', true);

        $this->setWallet(false);

        $tableToken = $this->guest()->postJson('/api/sessions', ['table_token' => $this->table->qr_code_token, 'phone' => self::PHONE])
            ->assertCreated()
            ->assertJsonPath('restaurant.wallet_enabled', false)
            ->json('token');

        // O token da mesa pede normalmente...
        $this->as($tableToken)->postJson('/api/orders', ['items' => [['product_id' => $this->prato->id, 'quantity' => 1]]])
            ->assertCreated();

        // ...mas nunca abre a conta, nem depois de religar a carteira.
        $this->setWallet(true);
        $this->as($tableToken)->getJson('/api/client/orders')->assertForbidden();
        $this->as($tableToken)->postJson('/api/client/delivery-orders', $this->deliveryPayload())->assertForbidden();

        // A conta de verdade volta a funcionar ao religar.
        $this->as()->getJson('/api/client/me')->assertOk()->assertJsonPath('user.has_account', true);
    }

    public function test_carteira_desligada_cliente_anonimo_da_mesa_nao_cria_conta(): void
    {
        $this->setWallet(false);

        $tableToken = $this->guest()->postJson('/api/sessions', ['table_token' => $this->table->qr_code_token, 'phone' => '84911112222'])
            ->assertCreated()->json('token');

        $this->as($tableToken)->postJson('/api/client/account', ['password' => self::PASSWORD, 'accept_terms' => true])
            ->assertForbidden()->assertJsonPath('wallet_disabled', true);
    }

    // ─── Localização exata para o entregador ────────────────

    public function test_localizacao_do_gps_chega_ao_painel_com_precisao_e_links(): void
    {
        $id = $this->as()->postJson('/api/client/delivery-orders', $this->deliveryPayload([
            'lat' => -1.4558, 'lng' => -48.4902, 'source' => 'gps', 'accuracy' => 12.6,
        ]))->assertCreated()->json('delivery.id');

        $session = AppSession::find($id);
        $this->assertSame('gps', $session->delivery_location_source);
        $this->assertSame(13, $session->delivery_location_accuracy_m);

        $delivery = collect($this->asStaff($this->cashier)->getJson('/api/caixa/deliveries')->assertOk()->json('deliveries'))
            ->firstWhere('id', $id);

        $this->assertSame(['lat' => -1.4558, 'lng' => -48.4902, 'source' => 'gps', 'accuracy_m' => 13], $delivery['location']);
        $this->assertStringContainsString('destination=-1.4558,-48.4902', $delivery['maps_url']);
        $this->assertStringContainsString('ll=-1.4558,-48.4902', $delivery['waze_url']);
    }

    public function test_ponto_marcado_no_mapa_nao_guarda_precisao_e_sem_ponto_segue_pelo_endereco(): void
    {
        $id = $this->as()->postJson('/api/client/delivery-orders', $this->deliveryPayload([
            'lat' => -1.45, 'lng' => -48.49, 'source' => 'mapa', 'accuracy' => 5,
        ]))->assertCreated()->json('delivery.id');

        $this->assertSame('mapa', AppSession::find($id)->delivery_location_source);
        $this->assertNull(AppSession::find($id)->delivery_location_accuracy_m);

        // Taxa fixa (sem zonas): o ponto é opcional.
        $this->as()->postJson('/api/client/delivery-orders', $this->deliveryPayload())->assertCreated();

        $this->as()->postJson('/api/client/delivery-orders', $this->deliveryPayload(['lat' => -1.45, 'lng' => -48.49, 'source' => 'satelite']))
            ->assertUnprocessable();
    }

    public function test_ticket_da_cozinha_de_entrega_sai_como_entrega(): void
    {
        $id = $this->as()->postJson('/api/client/delivery-orders', $this->deliveryPayload())->assertCreated()->json('delivery.id');

        $order = Order::where('session_id', $id)->firstOrFail();

        $this->assertSame('ENTREGA', app(PrintService::class)->buildPayload($order)['consumption']);
    }
}
