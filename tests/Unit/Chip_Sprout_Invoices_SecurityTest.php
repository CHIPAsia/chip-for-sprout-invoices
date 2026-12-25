<?php
/**
 * Regression tests for the security fixes: purchase lock failure, refund
 * marker/fail-closed behaviour, and the redirect return-message guard.
 *
 * @package ChipForSproutInvoices
 */

namespace ChipForSproutInvoices\Tests\Unit;

use Chip_Sprout_Invoices_Refund;
use Chip_Sprout_Invoices_Listener;
use SI_Chip_EC;
use SI_Payment;
use WP_Mock;
use PHPUnit\Framework\TestCase;

/**
 * Test payment double.
 */
class Fake_Security_Payment extends SI_Payment {

	/** @var string */
	public $id = '42';

	/** @var string */
	public $status = self::STATUS_COMPLETE;

	/** @var float */
	public $amount = 100.0;

	/** @var array */
	public $data = array();

	/**
	 * @param string $key Meta key.
	 * @param bool   $single Single.
	 * @return mixed
	 */
	public function get_post_meta( $key, $single = true ) {
		return $GLOBALS['sa_chip_test_post_meta'][ $this->id ][ $key ] ?? '';
	}

	/** @return string */
	public function get_id() {
		return $this->id;
	}

	/** @return string */
	public function get_status() {
		return $this->status;
	}

	/** @return float */
	public function get_amount() {
		return $this->amount;
	}

	/**
	 * @param string $status Status.
	 * @return void
	 */
	public function set_status( $status ) {
		$this->status = $status;
	}

	/** @return array */
	public function get_data() {
		return $this->data;
	}

	/**
	 * @param array $data Data.
	 * @return void
	 */
	public function set_data( $data ) {
		$this->data = $data;
	}
}

/**
 * Minimal wpdb double for the refund marker option queries.
 */
class Fake_Options_WPDB {

	/** @var string */
	public $options = 'wp_options';

	/** @var array */
	private $args = array();

	/**
	 * @param string $query Query.
	 * @param mixed  ...$args Args.
	 * @return string
	 */
	public function prepare( $query, ...$args ) {
		$this->args = $args;
		return $query;
	}

	/**
	 * @param string $sql SQL.
	 * @return int
	 */
	public function query( $sql ) {
		$options = &$GLOBALS['sa_chip_test_options'];

		if ( false !== strpos( $sql, 'INSERT IGNORE' ) ) {
			$name  = (string) $this->args[0];
			$value = (string) $this->args[1];
			if ( array_key_exists( $name, $options ) ) {
				return 0;
			}
			$options[ $name ] = $value;
			return 1;
		}

		if ( false !== strpos( $sql, 'DELETE FROM' ) ) {
			$name  = (string) $this->args[0];
			$value = (string) $this->args[1];
			if ( array_key_exists( $name, $options ) && (string) $options[ $name ] === $value ) {
				unset( $options[ $name ] );
				return 1;
			}
		}

		return 0;
	}
}

/**
 * @covers \Chip_Sprout_Invoices_Refund
 * @covers \Chip_Sprout_Invoices_Listener
 */
class Chip_Sprout_Invoices_SecurityTest extends TestCase {

	/** @var array */
	private $options = array();

	/** @var int */
	private $refund_posts = 0;

	/** @var string */
	private $purchase_status = 'paid';

	/** @var string */
	private $refund_availability = 'all';

	/**
	 * Loads plugin classes once per process.
	 *
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		foreach ( array( 'listener', 'refund', 'ec' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . "/includes/class-chip-si-{$file}.php";
		}
	}

	public function setUp(): void {
		parent::setUp();
		WP_Mock::setUp();
		$GLOBALS['sa_chip_test_options']   = array();
		$this->options                     =& $GLOBALS['sa_chip_test_options'];
		$this->refund_posts                = 0;
		$this->purchase_status             = 'paid';
		$this->refund_availability         = 'all';
		$GLOBALS['wpdb']                   = new Fake_Options_WPDB();
		$GLOBALS['sa_chip_test_post_meta'] = array();

		WP_Mock::userFunction( 'wp_cache_delete' )->andReturn( true );

		WP_Mock::userFunction( 'sanitize_text_field' )->andReturnUsing(
			static function ( $value ) {
				return trim( (string) $value );
			}
		);
		WP_Mock::userFunction( '__' )->andReturnUsing(
			static function ( $text ) {
				return $text;
			}
		);
		WP_Mock::userFunction( 'sa_get_formatted_money' )->andReturnUsing(
			static function ( $amount ) {
				return 'RM ' . number_format( (float) $amount, 2 );
			}
		);
		WP_Mock::userFunction( 'get_option' )->andReturnUsing(
			function ( $key, $default = false ) {
				if ( array_key_exists( $key, $this->options ) ) {
					return $this->options[ $key ];
				}
				return $default;
			}
		);
		WP_Mock::userFunction( 'add_option' )->andReturnUsing(
			function ( $key, $value, $deprecated = '', $autoload = 'yes' ) {
				if ( array_key_exists( $key, $this->options ) ) {
					return false;
				}
				$this->options[ $key ] = $value;
				return true;
			}
		);
		WP_Mock::userFunction( 'delete_option' )->andReturnUsing(
			function ( $key ) {
				unset( $this->options[ $key ] );
				return true;
			}
		);
		WP_Mock::userFunction( 'update_post_meta' )->andReturnUsing(
			static function ( $post_id, $key, $value ) {
				$GLOBALS['sa_chip_test_post_meta'][ (string) $post_id ][ $key ] = $value;
				return true;
			}
		);
		WP_Mock::userFunction( 'delete_post_meta' )->andReturnUsing(
			static function ( $post_id, $key ) {
				unset( $GLOBALS['sa_chip_test_post_meta'][ (string) $post_id ][ $key ] );
				return true;
			}
		);
	}

	public function tearDown(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['sa_chip_test_post_meta'], $GLOBALS['sa_chip_test_options'] );
		WP_Mock::tearDown();
		parent::tearDown();
	}

	/**
	 * A lock timeout returns false and marks the failure as transient.
	 */
	public function test_record_purchase_returns_false_on_lock_timeout(): void {
		$GLOBALS['wpdb'] = new class() {
			/**
			 * @param string $query Query.
			 * @param mixed  ...$args Args.
			 * @return string
			 */
			public function prepare( $query, ...$args ) {
				return $query;
			}

			/**
			 * @param string $query Query.
			 * @return string
			 */
			public function get_var( $query ) {
				return '0';
			}
		};

		$this->assertFalse( SI_Chip_EC::record_purchase( array( 'id' => 'p-lock', 'status' => 'paid' ) ) );
		$this->assertTrue( SI_Chip_EC::$last_record_transient_failure );
	}

	/**
	 * Fail-closed refund when the gateway ref usability lookup fails.
	 */
	public function test_refund_fails_closed_when_gateway_lookup_fails(): void {
		$this->options['si_chip_secret_key'] = 'test_secret';
		$this->options['si_chip_brand_id']   = 'test_brand';

		$payment = $this->make_payment();
		$GLOBALS['sa_chip_test_post_meta']['42']['_chip_purchase_id'] = 'purchase-1';

		WP_Mock::userFunction( 'wp_remote_request' )->andReturn( new \WP_Error( 'http', 'network down' ) );
		WP_Mock::userFunction( 'is_wp_error' )->andReturnUsing(
			static function ( $thing ) {
				return $thing instanceof \WP_Error;
			}
		);

		$result = Chip_Sprout_Invoices_Refund::refund_payment( $payment );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'si_chip_refund_lookup_failed', $result->get_error_code() );
		$this->assertSame( 0, $this->refund_posts );
	}

	/**
	 * Fail-closed refund when the gateway reports refund availability other than all.
	 */
	public function test_refund_fails_closed_when_availability_is_not_all(): void {
		$this->options['si_chip_secret_key'] = 'test_secret';
		$this->options['si_chip_brand_id']   = 'test_brand';
		$this->refund_availability            = 'none';

		$payment = $this->make_payment();
		$GLOBALS['sa_chip_test_post_meta']['42']['_chip_purchase_id'] = 'purchase-1';

		$this->mock_http();

		$result = Chip_Sprout_Invoices_Refund::refund_payment( $payment );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'si_chip_not_refundable_here', $result->get_error_code() );
		$this->assertSame( 0, $this->refund_posts );
	}

	/**
	 * pending_refund persists a pending marker that blocks a second refund and
	 * re-checks gateway status before allowing another attempt.
	 */
	public function test_pending_refund_marker_blocks_second_refund(): void {
		$this->options['si_chip_secret_key'] = 'test_secret';
		$this->options['si_chip_brand_id']   = 'test_brand';

		$payment = $this->make_payment();
		$GLOBALS['sa_chip_test_post_meta']['42']['_chip_purchase_id'] = 'purchase-1';

		$this->mock_http();

		$first = Chip_Sprout_Invoices_Refund::refund_payment( $payment );

		$this->assertIsString( $first );
		$this->assertArrayHasKey( '_chip_refund_pending', $GLOBALS['sa_chip_test_post_meta']['42'] );
		$this->assertArrayHasKey( 'si_chip_refund_pending_42', $this->options );
		$this->assertSame( 1, $this->refund_posts );

		$this->purchase_status = 'pending_refund';
		$second                = Chip_Sprout_Invoices_Refund::refund_payment( $payment );

		$this->assertInstanceOf( \WP_Error::class, $second );
		$this->assertSame( 'si_chip_refund_in_progress', $second->get_error_code() );
		$this->assertSame( 1, $this->refund_posts );
	}

	/**
	 * Success message requires a recorded payment; cancel/error require none.
	 */
	public function test_return_message_guard_cases(): void {
		$reflection = new \ReflectionClass( Chip_Sprout_Invoices_Listener::class );
		$listener   = $reflection->newInstanceWithoutConstructor();
		$method     = $reflection->getMethod( 'get_return_message' );
		$method->setAccessible( true );

		$this->assertNull( $method->invoke( $listener, 'paid', false, 0.0 ) );
		$this->assertIsArray( $method->invoke( $listener, 'paid', true, 0.0 ) );
		$this->assertNull( $method->invoke( $listener, 'cancel', true, 100.0 ) );
		$this->assertIsArray( $method->invoke( $listener, 'cancel', false, 100.0 ) );
		$this->assertNull( $method->invoke( $listener, 'error', true, 100.0 ) );
		$this->assertIsArray( $method->invoke( $listener, 'error', false, 100.0 ) );
	}

	/** @return Fake_Security_Payment */
	private function make_payment() {
		$payment        = new Fake_Security_Payment();
		$payment->id    = '42';
		$payment->status = SI_Payment::STATUS_COMPLETE;
		$payment->amount = 100.0;
		return $payment;
	}

	/**
	 * Stubs HTTP for the refund flow.
	 *
	 * @return void
	 */
	private function mock_http() {
		WP_Mock::userFunction( 'wp_remote_request' )->andReturnUsing(
			function ( $url, $args ) {
				if ( false !== strpos( $url, '/refund/' ) ) {
					$this->refund_posts++;
					$body = array( 'id' => 'refund-1', 'status' => 'pending_refund' );
				} else {
					$body = array(
						'id'                  => 'purchase-1',
						'status'              => $this->purchase_status,
						'refund_availability' => $this->refund_availability,
					);
				}

				return array(
					'body'     => wp_json_encode( $body ),
					'response' => array( 'code' => 200 ),
				);
			}
		);
		WP_Mock::userFunction( 'wp_remote_retrieve_body' )->andReturnUsing(
			static function ( $response ) {
				return $response['body'];
			}
		);
		WP_Mock::userFunction( 'wp_remote_retrieve_response_code' )->andReturnUsing(
			static function ( $response ) {
				return $response['response']['code'];
			}
		);
		WP_Mock::userFunction( 'is_wp_error' )->andReturnUsing(
			static function ( $thing ) {
				return $thing instanceof \WP_Error;
			}
		);
		WP_Mock::userFunction( 'apply_filters' )->andReturnUsing(
			static function ( $tag, $value ) {
				return $value;
			}
		);
	}
}
