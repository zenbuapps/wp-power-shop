<?php
/**
 * `woocommerce_add_cart_item_data` 收到非整數規格編號時不可中斷加購
 *
 * ── 背景 ────────────────────────────────────────────────────
 *
 * WooCommerce 的一般加購（網址 `?add-to-cart=`、商品頁按鈕、`?wc-ajax=add_to_cart`）
 * 套用 `woocommerce_add_to_cart_validation` 時**只給 3 個參數**，不含 $variation_id。
 * WooCommerce Subscriptions 的 `WC_Subscriptions_Cart_Validator::maybe_empty_cart()`
 * 於是取用自己的預設值 `$variation_id = ''`，並在「混合結帳」關閉時
 * （`woocommerce_subscriptions_multiple_purchase` 不是 'yes'）原樣轉傳給 `woocommerce_add_cart_item_data`。
 *
 * 本外掛有兩個 callback 掛在該 filter（priority 5 / 10），原本都宣告 `int $variation_id`
 * ⇒ PHP 8 拋 TypeError ⇒ 訂閱商品加入購物車回 500。**與商品是否屬於賣場無關**。
 *
 * ⚠️ 前半段測試一律走 apply_filters()，不直接呼叫 method：
 *    本檔是 strict_types，直接呼叫會連 '123' 都拋錯，與 WP_Hook（弱型別）實際行為不同。
 *
 * @group profit_shop
 * @group woocommerce
 * @group cart
 */

declare( strict_types=1 );

namespace Tests\Integration\Infrastructure\WooCommerce;

use J7\PowerShop\Domains\ProfitShop\Domain\Entity\OverrideItem;
use J7\PowerShop\Domains\ProfitShop\Domain\Entity\ProfitShop;
use J7\PowerShop\Domains\ProfitShop\Domain\ValueObject\InflatedCount;
use J7\PowerShop\Domains\ProfitShop\Domain\ValueObject\PriceOverride;
use J7\PowerShop\Domains\ProfitShop\Domain\ValueObject\ProfitRate;
use J7\PowerShop\Domains\ProfitShop\Domain\ValueObject\ShopMode;
use J7\PowerShop\Domains\ProfitShop\Domain\ValueObject\VariationOverride;
use J7\PowerShop\Domains\ProfitShop\Infrastructure\Persistence\CptProfitShopRepository;
use Tests\Integration\TestCase;

/**
 * 非整數規格編號測試
 */
final class AddCartItemDataVariationIdTest extends TestCase {

	/** @var int 分潤夥伴 term ID */
	private int $partner_term_id = 0;

	/**
	 * 清空購物車與請求參數，建立夥伴
	 */
	public function set_up(): void {
		parent::set_up();

		$this->reset_request();
		\WC()->cart->empty_cart();
		\wc_clear_notices();

		$term                  = \wp_insert_term( 'Variation Id Partner ' . uniqid(), 'profit_partner' );
		$this->partner_term_id = is_array( $term ) ? (int) $term['term_id'] : 0;
	}

	/**
	 * 還原全域狀態
	 */
	public function tear_down(): void {
		$this->reset_request();
		\WC()->cart->empty_cart();
		\wc_clear_notices();
		parent::tear_down();
	}

	// ========== 不依賴 WooCommerce Subscriptions（CI 也會跑） ==========

	/**
	 * 🔴 核心回歸：與賣場無關的商品，任何形式的「沒有規格」都原樣放行
	 *
	 * @test
	 * @group error
	 * @dataProvider provide_empty_variation_ids
	 *
	 * @param mixed $variation_id 上游傳入的規格編號
	 */
	public function test_empty_variation_id_passes_through_without_error( $variation_id ): void {
		$product_id = $this->createSimpleProduct()->get_id();

		$this->assertSame(
			[ 'foo' => 'bar' ],
			\apply_filters( 'woocommerce_add_cart_item_data', [ 'foo' => 'bar' ], $product_id, $variation_id, 1 )
		);
	}

	/**
	 * 賣場商品：空白規格與整數 0 必須產生**完全相同**的分潤 meta 與簽章
	 *
	 * 若兩者不同，訂閱外掛在驗證階段算出的 cart item key 會與實際加入時不同，
	 * 導致重複加購同一商品時購物車被誤清空。
	 *
	 * @test
	 * @group edge
	 * @dataProvider provide_empty_variation_ids
	 *
	 * @param mixed $variation_id 上游傳入的規格編號
	 */
	public function test_empty_variation_id_signs_identically_to_zero( $variation_id ): void {
		$product_id = $this->createSimpleProduct( [ 'regular_price' => '1000' ] )->get_id();

		$_POST['profit_shop_id'] = (string) $this->create_shop( $product_id );

		$expected = \apply_filters( 'woocommerce_add_cart_item_data', [], $product_id, 0, 1 );

		$this->assertSame( '600.00', $expected['_profit_price_override'] ?? null, '測試前提：賣場覆寫價必須生效' );
		$this->assertSame(
			$expected,
			\apply_filters( 'woocommerce_add_cart_item_data', [], $product_id, $variation_id, 1 )
		);
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public function provide_empty_variation_ids(): array {
		return [
			'空字串（訂閱外掛的預設值）' => [ '' ],
			'null'                       => [ null ],
			'false'                      => [ false ],
			'字串 0'                     => [ '0' ],
			'非數字字串'                 => [ 'abc' ],
			'陣列'                       => [ [] ],
		];
	}

	/**
	 * 向後相容：有效的規格編號（整數或數字字串）仍套用**變體層**覆寫價
	 *
	 * 數字字串在修正前靠弱型別轉換可以運作，放寬型別後不可退化成 0。
	 *
	 * @test
	 * @group happy
	 */
	public function test_valid_variation_id_still_uses_variation_override(): void {
		$product_id = $this->createVariableProduct()->get_id();

		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $product_id );
		$variation->set_regular_price( '1000' );
		$variation->set_status( 'publish' );
		$variation_id = $variation->save();

		$_POST['profit_shop_id'] = (string) $this->create_shop( $product_id, $variation_id );

		$from_int = \apply_filters( 'woocommerce_add_cart_item_data', [], $product_id, $variation_id, 1 );

		$this->assertSame( '333.00', $from_int['_profit_price_override'] ?? null );
		$this->assertSame(
			$from_int,
			\apply_filters( 'woocommerce_add_cart_item_data', [], $product_id, (string) $variation_id, 1 )
		);
	}

	// ========== 真實 WooCommerce Subscriptions ==========

	/**
	 * 🔴 端到端：`?add-to-cart=` 加入簡單訂閱商品
	 *
	 * 走 WC_Form_Handler 真實入口，$variation_id = '' 由訂閱外掛自己產生，不是測試塞的。
	 *
	 * @test
	 * @group happy
	 */
	public function test_simple_subscription_can_be_added_via_form_handler(): void {
		$product_id = $this->create_subscription_product();

		$this->add_via_form_handler( $product_id );

		$this->assertSame( [ $product_id ], $this->cart_product_ids() );
		$this->assertSame( 0, \wc_notice_count( 'error' ) );
	}

	/**
	 * 賣場內的訂閱商品：加購成功且套用賣場覆寫價
	 *
	 * @test
	 * @group happy
	 */
	public function test_shop_subscription_is_added_with_override_price(): void {
		$product_id = $this->create_subscription_product();

		$_POST['profit_shop_id'] = (string) $this->create_shop( $product_id );

		$this->add_via_form_handler( $product_id );
		// 重複加購同一商品：cart item key 必須一致 ⇒ 數量累加，而不是購物車被訂閱外掛清空重來
		$this->add_via_form_handler( $product_id );

		\WC()->cart->calculate_totals();
		$items = array_values( \WC()->cart->get_cart() );

		$this->assertCount( 1, $items );
		$this->assertSame( 2, (int) $items[0]['quantity'] );
		$this->assertSame( '600.00', (string) $items[0]['data']->get_price() );
	}

	/**
	 * `?wc-ajax=add_to_cart` 的驗證階段同樣只給 3 個參數
	 *
	 * @test
	 * @group happy
	 */
	public function test_three_argument_validation_passes_for_subscription(): void {
		$product_id = $this->create_subscription_product();

		$this->assertTrue( \apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, 1 ) );
	}

	// ========== Helpers ==========

	/**
	 * 建立簡單訂閱商品；未安裝訂閱外掛則略過該測試
	 */
	private function create_subscription_product(): int {
		if ( ! class_exists( 'WC_Subscriptions_Cart_Validator' ) ) {
			$this->markTestSkipped( 'WooCommerce Subscriptions 未安裝（以 .wp-env.override.json 掛入本機的付費外掛）' );
		}

		// 只有混合結帳關閉時，訂閱外掛才會在驗證階段轉傳空字串
		\update_option( 'woocommerce_subscriptions_multiple_purchase', 'no' );

		$product = new \WC_Product_Subscription();
		$product->set_name( 'Variation Id Subscription ' . uniqid() );
		$product->set_regular_price( '1000' );
		$product->set_status( 'publish' );
		$product->update_meta_data( '_subscription_price', '1000' );
		$product->update_meta_data( '_subscription_period', 'month' );
		$product->update_meta_data( '_subscription_period_interval', '1' );
		$product->update_meta_data( '_subscription_length', '0' );

		return $product->save();
	}

	/**
	 * 走 WooCommerce 表單入口加購
	 *
	 * @param int $product_id 商品 ID
	 */
	private function add_via_form_handler( int $product_id ): void {
		// 訂閱外掛加購後會導向結帳頁並 exit；TestCase 會在 tear_down 還原 hook
		\add_filter( 'woocommerce_add_to_cart_redirect', '__return_false', PHP_INT_MAX );
		$_REQUEST['add-to-cart'] = (string) $product_id;
		\WC_Form_Handler::add_to_cart_action( false );
	}

	/**
	 * @return int[]
	 */
	private function cart_product_ids(): array {
		return array_values( array_map( 'intval', array_column( \WC()->cart->get_cart(), 'product_id' ) ) );
	}

	/**
	 * 建立賣場：商品層覆寫 800/600；有給規格編號時該規格另覆寫 444/333
	 *
	 * @param int      $product_id   商品 ID
	 * @param int|null $variation_id 規格編號
	 */
	private function create_shop( int $product_id, ?int $variation_id = null ): int {
		$variations = null === $variation_id ? [] : [
			$variation_id => new VariationOverride( new PriceOverride( '444', '333', null ), new InflatedCount( 0 ) ),
		];

		return CptProfitShopRepository::instance()->save(
			new ProfitShop(
				id: 0,
				title: 'Variation Id Shop ' . uniqid(),
				slug: 'variation-id-shop-' . uniqid(),
				status: 'publish',
				mode: ShopMode::PAGE,
				partner_term_id: $this->partner_term_id,
				rate: new ProfitRate( 10 ),
				items: [
					new OverrideItem(
						product_id: $product_id,
						override: new PriceOverride( '800', '600', null ),
						inflated_count: new InflatedCount( 0 ),
						variations: $variations
					),
				],
				settings: []
			)
		);
	}

	/** 清除會影響加購的請求參數 */
	private function reset_request(): void {
		unset( $_REQUEST['add-to-cart'], $_GET['profit_shop_id'], $_POST['profit_shop_id'] );
	}
}
