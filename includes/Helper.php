<?php

namespace WooMS;

class Helper {

	public static function get_session_id() {
		return \WooMS\Products\get_session_id();
	}

	/**
	 * we have to use this method, instead lagacy
	 */
	public static function get_product_id_by_uuid_old( $uuid ) {

		if ( strpos( $uuid, 'http' ) !== false ) {
			// Удаляем префиксы для любых сущностей
			$patterns = [
				'https://online.moysklad.ru/api/remap/1.1/entity/product/',
				'https://online.moysklad.ru/api/remap/1.2/entity/product/',
				'https://api.moysklad.ru/api/remap/1.1/entity/product/',
				'https://api.moysklad.ru/api/remap/1.2/entity/product/',
				'https://online.moysklad.ru/api/remap/1.1/entity/variant/',
				'https://online.moysklad.ru/api/remap/1.2/entity/variant/',
				'https://api.moysklad.ru/api/remap/1.1/entity/variant/',
				'https://api.moysklad.ru/api/remap/1.2/entity/variant/',
			];
			$uuid = str_replace( $patterns, '', $uuid );
			// Если остались параметры, обрезаем
			$uuid = preg_replace( '/\?.*$/', '', $uuid );
		}

		// Ищем по wooms_id_ + UUID
		$posts = get_posts( [
			'post_type' => [ 'product', 'product_variation' ],
			'meta_key' => 'wooms_id_' . $uuid,
		] );

		if ( isset( $posts[0]->ID ) ) {
			return $posts[0]->ID;
		}

		// Ищем по чистому UUID (прямой wooms_id)
		$posts = get_posts( [
			'post_type' => [ 'product', 'product_variation' ],
			'meta_key' => 'wooms_id',
			'meta_value' => $uuid
		] );

		if ( empty( $posts[0]->ID ) ) {
			return false;
		} else {
			return $posts[0]->ID;
		}
	}

	/**
	 * Get product variant ID
	 *
	 * @param string $uuid UUID или URL сущности МойСклад.
	 * @return int|false ID товара/вариации или false.
	 */
	public static function get_product_id_by_uuid( $uuid ) {
		if ( strpos( $uuid, 'http' ) !== false ) {
			// Удаляем префиксы для любых сущностей
			$patterns = [
				'https://online.moysklad.ru/api/remap/1.1/entity/product/',
				'https://online.moysklad.ru/api/remap/1.2/entity/product/',
				'https://api.moysklad.ru/api/remap/1.1/entity/product/',
				'https://api.moysklad.ru/api/remap/1.2/entity/product/',
				'https://online.moysklad.ru/api/remap/1.1/entity/variant/',
				'https://online.moysklad.ru/api/remap/1.2/entity/variant/',
				'https://api.moysklad.ru/api/remap/1.1/entity/variant/',
				'https://api.moysklad.ru/api/remap/1.2/entity/variant/',
			];
			$uuid = str_replace( $patterns, '', $uuid );
			// Если остались параметры, обрезаем
			$uuid = preg_replace( '/\?.*$/', '', $uuid );
		}

		// Ищем по чистому UUID (прямой wooms_id) fastest
		$args = array(
			'post_type' => [ 'product', 'product_variation' ],
			'numberposts' => 1,
			'meta_query' => array(
				array(
					'key' => 'wooms_id',
					'value' => $uuid,
				),
			),
			'no_found_rows' => true,
			'update_post_term_cache' => false,
			'update_post_meta_cache' => false,
			'cache_results' => false,
		);

		$posts = get_posts( $args );
		if ( empty( $posts[0]->ID ) ) {
			return false;
		}

		return $posts[0]->ID;
	}

	public static function log( string $message, $class = 'WooMS', array $data = [] ) {
		if ( ! Logger::is_enable() ) {
			return;
		}

		if ( ! empty( $data ) ) {

			if ( is_array( $data ) ) {
				$data = json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );
			} else {
				$data = wc_print_r( $data, true );
			}

			$data = wp_trim_words( $data, 300 );
			$message .= PHP_EOL . '-' . PHP_EOL . $data;
		}

		$source = str_replace( '\\', '-', $class );

		$logger = wc_get_logger();
		$context = array( 'source' => $source );
		$logger->info( $message, $context );
	}

	public static function log_error( string $message, $class = 'WooMS', array $data = [] ) {

		if ( ! Logger::is_enable() ) {
			return;
		}

		if ( ! empty( $data ) ) {

			if ( is_array( $data ) ) {
				$data = json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );
			} else {
				$data = wc_print_r( $data, true );
			}

			$data = wp_trim_words( $data, 300 );
			$message .= PHP_EOL . '-' . PHP_EOL . $data;
		}

		$source = str_replace( '\\', '-', $class );

		$logger = wc_get_logger();
		$context = array( 'source' => $source );
		$logger->error( $message, $context );

	}


	public static function get_timestamp_last_job_by_hook($hook){
		$store = \ActionScheduler::store();
		$data = $store->query_actions([
		  'hook' => $hook,
		  'orderby' => 'date',
		  'order' => 'DESC',
		]);

		if(empty($data[0])){
		  return null;
		}

		$date = $store->get_date($data[0]);
		$date->setTimezone(new \DateTimeZone(wp_timezone_string()));
		return $date->format('Y-m-d H:i:s');
	  }

	/**
	 * Очистка всех дублей и исторических привязок UUID и закрепление за целевым товаром.
	 *
	 * @param string $uuid              UUID сущности МойСклад.
	 * @param int    $target_product_id ID товара-владельца в WooCommerce.
	 * @return array Сообщения для лога.
	 */
	public static function clean_uuid_bindings( $uuid, $target_product_id ) {
		global $wpdb;
		$logs = [];

		// 1. Удаляем все исторические ключи wooms_id_{uuid} глобально
		$deleted = $wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s",
			'wooms_id_' . $uuid
		) );
		if ( $deleted ) {
			$logs[] = sprintf( 'Удалено %d исторических ключей wooms_id_%s', $deleted, $uuid );
		}

		// 2. Ищем другой товар с прямым wooms_id = этот UUID
		$existing_product_id = self::get_product_id_by_uuid( $uuid );
		if ( $existing_product_id && $existing_product_id != $target_product_id ) {
			delete_post_meta( $existing_product_id, 'wooms_id' );
			$wpdb->query( $wpdb->prepare(
				"DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE 'wooms_id_%'",
				$existing_product_id
			) );
			$logs[] = sprintf( 'Удалена дублирующая привязка UUID %s у товара %d', $uuid, $existing_product_id );
		}

		// 3. Гарантируем прямой wooms_id на целевом товаре
		$current = get_post_meta( $target_product_id, 'wooms_id', true );
		if ( $current != $uuid ) {
			update_post_meta( $target_product_id, 'wooms_id', $uuid );
			$logs[] = sprintf( 'Установлен wooms_id = %s для товара %d', $uuid, $target_product_id );
		}

		// 4. Удаляем остаточные исторические ключи у целевого товара
		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE 'wooms_id_%'",
			$target_product_id
		) );

		return $logs;
	}
}
