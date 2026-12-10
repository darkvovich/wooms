<?php

namespace WooMS;

use WC_Product;
use function WooMS\request;

use function WooMS\get_config as get_config;
use function WooMS\get_config_name as get_config_name;

defined('ABSPATH') || exit; // Exit if accessed directly

/**
 * Synchronization the stock of goods from MoySklad
 */
class ProductStocks
{

	/**
	 * Используется для создания хука, расписания и как мета ключ очереди задач в мета полях продуктов
	 */
	static public $walker_hook_name = 'wooms_assortment_sync';

	/**
	 * Save state in DB
	 *
	 * @var string
	 */
	public static $state_transient_key = 'wooms_assortmen_state';

	/**
	 * Transient со списком товаров, протолкнутых в ближайший батч остатков
	 *
	 * @var string
	 */
	public static $priority_transient_key = 'wooms_stock_priority_parents';

	public static function init()
	{

		add_filter('wooms_stock_product_save', [__CLASS__, 'update_manage_stock'], 10, 2);

		add_action('wooms_assortment_sync', [__CLASS__, 'batch_handler']);

		add_filter('wooms_product_update', array(__CLASS__, 'update_product'), 30, 2);
		add_filter('wooms_variation_save', array(__CLASS__, 'update_variation'), 30, 2);

		add_filter('wooms_assortment_sync_filters', array(__CLASS__, 'assortment_add_filter_by_warehouse_id'), 10);
		add_filter('wooms_stock_log_data', array(__CLASS__, 'add_warehouse_name_to_log_data'), 10);

		add_action('wooms_variations_batch_end', [__CLASS__, 'restart_after_batch']);
		add_action('wooms_products_batch_end', [__CLASS__, 'restart_after_batch']);

		add_action('admin_init', [__CLASS__, 'add_settings'], 30);
		add_action('wooms_tools_sections', array(__CLASS__, 'display_state'), 17);

		// add_filter( 'wooms_stock_type', array( __CLASS__, 'select_type_stock' ) );

	}

	public static function batch_handler($state = [])
	{
		global $wpdb;

		// Новый день — начинаем суточный счётчик заново.
		$current_day = current_time('Y-m-d');
		if (empty($state)) {
			$state = [
				'count' => 0,
				'state_day' => $current_day,
			];
		}

		if (($state['state_day'] ?? '') !== $current_day) {
			$state['count'] = 0;
			$state['state_day'] = $current_day;

			do_action(
				'wooms_logger',
				__CLASS__,
				'🔄 Суточный счётчик state сброшен.'
			);
		}

		$args = array(
			'post_type' => 'product',
			'post_status' => 'publish',
			'numberposts' => 30,
			'fields' => 'ids',
			'meta_query' => [
				[
					'key' => self::$walker_hook_name,
					'compare' => 'EXISTS',
				],
			],
			'tax_query' => [
				[
					'taxonomy' => 'product_type',
					'field'    => 'slug',
					'terms'    => 'variable',
				],
				[
					'taxonomy' => 'product_visibility',
					'field'    => 'slug',
					'terms'    => ['exclude-from-catalog'],
					'operator' => 'NOT IN',
				],
			],
			'no_found_rows' => true,
			'update_post_term_cache' => false,
			'update_post_meta_cache' => false,
			'cache_results' => false,
			'orderby' => 'ID',
			'order' => 'ASC',
		);
		// Приоритетные родители (протолкнутые товары) обрабатываем вне общей очереди по ID
		$parent_ids = self::get_priority_parent_ids();
		if (! empty($parent_ids)) {
			do_action(
				'wooms_logger',
				__CLASS__,
				sprintf('Приоритетный батч остатков: товары %s', implode(',', $parent_ids))
			);
		} else {
			$parent_ids = get_posts($args);
		}

		// Подсчёт общего количества родителей в очереди
		$total_in_queue = $wpdb->get_var($wpdb->prepare("
				SELECT COUNT(DISTINCT p.ID)
				FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = %s AND pm.meta_value = '1'
				WHERE p.post_type = 'product'
				AND p.post_status = 'publish'
			", self::$walker_hook_name));

		do_action('wooms_logger', __CLASS__, sprintf(
			'batch_handler: выбрано %d variable товаров. Осталось в очереди: %d родителей.',
			count($parent_ids),
			$total_in_queue
		));
		if (empty($parent_ids)) {
			// Проверяем, есть ли вариации с флагом (без учёта родителей)
			$variations_with_flag = $wpdb->get_var($wpdb->prepare("
				SELECT COUNT(DISTINCT p.ID)
				FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = %s AND pm.meta_value = '1'
				WHERE p.post_type = 'product_variation'
				AND p.post_status = 'publish'
			", self::$walker_hook_name));

			if ($variations_with_flag > 0) {
				do_action(
					'wooms_logger',
					__CLASS__,
					sprintf(
						'⚠️ Родителей с флагом нет, но в БД есть %d вариаций с флагом wooms_assortment_sync.',
						$variations_with_flag
					)
				);
			} else {
				do_action(
					'wooms_logger',
					__CLASS__,
					'✅ Родителей с флагом нет, и вариаций с флагом тоже нет. Цикл полностью завершён.'
				);
			}

			return false;
		}

		// Собираем все вариации для выбранных родителей
		$max_variations_per_batch = 200; // лимит
		$all_variation_ids = [];
		$all_uuids = [];
		$total_variations = 0;

		foreach ($parent_ids as $parent_id) {
			// Получаем вариации для родителя
			$variation_ids = get_posts([
				'post_type' => 'product_variation',
				'post_parent' => $parent_id,
				'post_status' => 'publish',
				'fields' => 'ids',
				'posts_per_page' => -1,
			]);

			$count = count($variation_ids);
			// Если добавление этого родителя превысит лимит – пропускаем его
			if ($total_variations + $count > $max_variations_per_batch) {
				continue;
			}

			foreach ($variation_ids as $vid) {
				$uuid = get_post_meta($vid, 'wooms_id', true);
				if ($uuid) {
					$all_uuids[] = $uuid;
					$all_variation_ids[] = $vid;
				}
			}
			$total_variations += $count;
		}

		do_action('wooms_logger', __CLASS__, 'batch_handler: собрано ' . count($all_uuids) . ' uuids для ' . count($all_variation_ids) . ' вариаций');
		// Если нет вариаций с wooms_id – удаляем флаги родителей, но планируем следующий батч
		if (empty($all_variation_ids)) {
			foreach ($parent_ids as $parent_id) {
				delete_post_meta($parent_id, self::$walker_hook_name);
				update_post_meta($parent_id, 'wooms_updated_stocks_timestamp', current_time('mysql'));
			}
			do_action('wooms_logger', __CLASS__, 'Нет вариаций с wooms_id, флаг удалён у родителей: ' . implode(',', $parent_ids));
			// Планируем следующий батч, чтобы проверить других родителей
			return as_schedule_single_action(time(), self::$walker_hook_name, [$state], 'WooMS');
		}

		$filters = array_map(fn($uuid) => 'id=' . $uuid, $all_uuids);
		$filters = apply_filters('wooms_assortment_sync_filters', $filters);
		$url = 'https://api.moysklad.ru/api/remap/1.2/entity/assortment';
		$url = add_query_arg('filter', implode(';', $filters), $url);

		//do_action('wooms_logger', __CLASS__, sprintf('Запрос на остатки %s', $url));

		try {
			$data = request($url);
		} catch (\Exception $e) {
			do_action('wooms_logger_error', __CLASS__, 'Ошибка запроса к API: ' . $e->getMessage());
			// В случае ошибки – не удаляем флаги, а просто планируем повтор через 5 минут
			return as_schedule_single_action(time() + 300, self::$walker_hook_name, [$state], 'WooMS');
		}

		// var_dump($data); exit;
		// Пустой ответ – удаляем флаги у всех вариаций и родителей
		if (empty($data['rows'])) {
			foreach ($parent_ids as $parent_id) {
				$variation_ids = get_posts([
					'post_type' => 'product_variation',
					'post_parent' => $parent_id,
					'fields' => 'ids',
					'posts_per_page' => -1,
				]);
				foreach ($variation_ids as $vid) {
					delete_post_meta($vid, self::$walker_hook_name);
				}
				delete_post_meta($parent_id, self::$walker_hook_name);
				update_post_meta($parent_id, 'wooms_empty_since', current_time('mysql'));
				update_post_meta($parent_id, 'wooms_updated_stocks_timestamp', current_time('mysql'));
			}
			do_action('wooms_logger', __CLASS__, 'Пустой ответ для родителей: ' . implode(',', $parent_ids) . '. Флаги вариаций и родителей удалены.');
			return as_schedule_single_action(time(), self::$walker_hook_name, [$state], 'WooMS');
		}

		// Обрабатываем полученные строки
		$ids = self::process_rows($data['rows']);
		if ($ids) {
			$state['last_ids'] = $ids;
		}

		// ---- Логирование остатков по каждому родителю ----
		$total_remaining = 0;
		foreach ($parent_ids as $parent_id) {
			$remaining = get_posts([
				'post_type'      => 'product_variation',
				'post_parent'    => $parent_id,
				'meta_query'     => [
					[
						'key'   => self::$walker_hook_name,
						'compare' => 'EXISTS',
					],
				],
				'fields'         => 'ids',
				'posts_per_page' => -1, // чтобы посчитать точное количество
			]);
			$remaining_count = count($remaining);
			$total_remaining += $remaining_count;

			if ($remaining_count > 0) {
				do_action(
					'wooms_logger',
					__CLASS__,
					sprintf(
						'Parent %d: осталось необработанных вариаций с флагом: %d',
						$parent_id,
						$remaining_count
					)
				);
			}

			// Если остались — флаг родителя НЕ удаляем, иначе удаляем (у вас уже есть эта логика)
			if (empty($remaining)) {
				delete_post_meta($parent_id, self::$walker_hook_name);
				delete_post_meta($parent_id, '_wooms_stock_sync_attempts');
			}
		}

		$state['count'] += count($data['rows']);

		// ---- Сводка по батчу ----
		$requested = count($all_uuids);
		$received  = count($data['rows']);
		$received_uuids = array_column($data['rows'], 'id');
		$missing_uuids = array_diff($all_uuids, $received_uuids);
		$processed = $received; // каждая полученная строка обработана в process_rows

		// Логируем статистику батча
		do_action(
			'wooms_logger',
			__CLASS__,
			sprintf(
				'Батч завершён. Родителей в пачке: %d. Вариаций запрошено: %d, Получено: %d, Обработано: %d, Осталось с flag (в пачке): %d',
				count($parent_ids),
				$requested,
				$received,
				$processed,
				$total_remaining
			)
		);
		if (!empty($missing_uuids)) {
			do_action(
				'wooms_logger',
				__CLASS__,
				sprintf(
					'Не получены данные для %d вариаций: %s',
					count($missing_uuids),
					implode(', ', $missing_uuids)
				)
			);
			// Эта вариация была удалена из состава родительского товара в МойСклад (возможно, её убрали из номенклатуры), но в WooCommerce она осталась как сиротская запись. Поэтому API ассортимента не возвращает её, и обновление остатков для неё никогда не произойдёт.
			// TODO: проверить логику удаления таких вариаций или написать
		}

		return as_schedule_single_action(time(), self::$walker_hook_name, [$state], 'WooMS');
	}

	public static function process_rows($rows)
	{
		$ids = [];
		foreach ($rows as $row) {
			$product_id = Helper::get_product_id_by_uuid($row['id']);
			if (! $product_id) {
				Helper::log_error('Не нашли продукт по uuid', __CLASS__, $row);
				continue;
			}
			$product = wc_get_product($product_id);
			if (! $product) {
				Helper::log_error('Не нашли продукт по $product_id', __CLASS__, $row);
				continue;
			}

			// В process_rows(), после получения $product
			$attempts = (int) $product->get_meta('_wooms_stock_sync_attempts');
			$product->update_meta_data('_wooms_stock_sync_attempts', $attempts + 1);
			// Если попыток больше 5, удаляем флаг и логируем ошибку
			if ($attempts >= 5) {
				$product->delete_meta_data(self::$walker_hook_name);
				$product->save();
				Helper::log_error('Превышено количество попыток обновления остатков для вариации ' . $product->get_id(), __CLASS__);
				continue; // пропускаем эту вариацию
			}

			$product = self::update_stock($product, $row);
			$product->update_meta_data('wooms_assortment_data', self::get_stock_data_log($row, $product_id));

			/**
			 * manage stock save
			 *
			 * issue https://github.com/wpcraft-ru/wooms/issues/287
			 */
			$product = apply_filters('wooms_stock_product_save', $product, $row);
			$previous_updated = 0;
			$current_updated = current_time('mysql');
			if ($product->is_type('variation')) {
				$previous_updated = $product->get_meta('wooms_updated_stocks_timestamp');

				$product->delete_meta_data(self::$walker_hook_name);
				// Обновление даты обновления остатков у вариации
				$product->update_meta_data('wooms_updated_stocks_timestamp', $current_updated);
				// После успешного обновления остатков
				$product->delete_meta_data('_wooms_stock_sync_attempts');
			}
			$ids[] = $product->save();

			// Обновление даты обновления остатков у родителя
			if ($product->is_type('variation')) {
				$parent_id = $product->get_parent_id();
				if ($parent_id) {
					update_post_meta($parent_id, 'wooms_updated_stocks_timestamp', $current_updated);
				}
				if (!empty($previous_updated)) {
					$previous_timestamp = strtotime($previous_updated);
					$current_timestamp  = strtotime($current_updated);
					if ($previous_timestamp && $current_timestamp > $previous_timestamp) {
						$interval = $current_timestamp - $previous_timestamp;

						$hours   = floor($interval / 3600);
						$minutes = floor(($interval % 3600) / 60);
						$seconds = $interval % 60;

						do_action(
							'wooms_logger',
							__CLASS__,
							sprintf(
								'STOCK_INTERVAL variation=%d parent=%d previous=%s current=%s interval=%dh %02dm %02ds (%d sec)',
								$product->get_id(),
								$product->get_parent_id(),
								$previous_updated,
								$current_updated,
								$hours,
								$minutes,
								$seconds,
								$interval
							)
						);
					}
				}
			}
		}

		return $ids;
	}

	public static function update_stock(WC_Product $product, $data_api): WC_Product
	{
		// если продукт вариативный, то его наличие определяется его вариациями и это отдельный поток хуков
		if ($product->get_type() === 'variable') {
			return $product;
		}

		/**
		 * Поле по которому берем остаток?
		 * quantity = это доступные остатки за вычетом резервов
		 * stock = это все остатки без учёта резерва
		 */
		if (get_config('stock_and_reserve')) {
			$stock = (int) ($data_api['quantity'] ?? 0);
		} else {
			$stock = (int) ($data_api['stock'] ?? 0);
		}

		if ($stock > 0) {
			$product->set_stock_quantity($stock);
			$product->set_stock_status('instock');
		} else {
			$product->set_stock_quantity(0);
			$product->set_stock_status('outofstock');
		}

		$log_data = [
			'stock' => $data_api['stock'],
			'quantity' => $data_api['quantity'],
			'type' => $product->get_type(),
		];

		if ($product->get_type() === 'variation') {
			$log_data['product_parent'] = $product->get_parent_id();
		}

		Helper::log(
			sprintf(
				'Остатки для продукта "%s" (ИД %s) = %s',
				$product->get_name(),
				$product->get_id(),
				$product->get_stock_quantity()
			),
			__CLASS__,
			$log_data
		);

		// Custom Code for YITH Filter
		if ($product->is_type('variation')) {
			$parent_id = $product->get_parent_id();
			$size_value = sanitize_title($product->get_attribute('size'));
			if (!empty($size_value)) {
				update_post_meta($parent_id, 'size_quantity_' . $size_value, $stock);
			}
			// Вариации без атрибута size пропускаем: для фильтра YITH по размеру мета не нужна
		}

		return $product;
	}

	/**
	 * Если у сайта включена опция управление остатками - установить остатки для товара
	 *
	 * @todo вероятно опция типа wooms_warehouse_count - более не нужна
	 */
	public static function update_manage_stock(WC_Product $product, $data_api): WC_Product
	{

		if (! get_option('woocommerce_manage_stock')) {
			return $product;
		}

		if (! $product->get_manage_stock()) {
			if ($product->get_type() === 'variable') {
				$product->set_manage_stock(false);
				Helper::log(
					sprintf(
						'Выключили управление запасами для продукта: %s (ИД %s)',
						$product->get_name(),
						$product->get_id()
					),
					__CLASS__
				);
			} else {
				$product->set_manage_stock(true);
				Helper::log(
					sprintf(
						'Включили управление запасами для продукта: %s (ИД %s)',
						$product->get_name(),
						$product->get_id()
					),
					__CLASS__
				);
			}
		}

		// для вариативных товаров доступность определяется наличием вариаций
		if ($product->get_type() === 'variation') {
			$parent_id = $product->get_parent_id();
			$parent_product = wc_get_product($parent_id);
			if (empty($parent_product)) {
				Helper::log_error(
					"Не нашли родительский продукт: {$parent_id}, вариация: {$product->get_id()}",
					__CLASS__
				);
				return $product;
			}
			if ($parent_product->get_manage_stock()) {
				Helper::log(
					sprintf(
						'У основного продукта отключили управление остатками: %s (ИД %s)',
						$parent_product->get_name(),
						$parent_id
					),
					__CLASS__
				);
				$parent_product->set_manage_stock(false);
				$parent_product->save();
			}
		}

		/**
		 * это похоже надо выпилить
		 *
		 * потому что это не относится к синку МС и должно управляться как то иначе
		 *
		 * если это тут оставлять, то эта отметка должна быть на стороне МС
		 */
		// if ( get_option( 'wooms_stock_empty_backorder' ) ) {
		// $product->set_backorders( 'notify' );
		// } else {
		// $product->set_backorders( 'no' );
		// }


		return $product;
	}

	/**
	 * get_stock_data_log
	 * for save log data to product meta
	 */
	public static function get_stock_data_log($row = [], $product_id = 0)
	{
		$data = [
			"stock" => $row['stock'],
			"reserve" => $row['reserve'],
			"inTransit" => $row['inTransit'],
			"quantity" => $row['quantity'],
		];

		$data = apply_filters('wooms_stock_log_data', $data, $product_id, $row);

		$data = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

		return $data;
	}


	public static function restart_after_batch()
	{
		if (! self::is_enable()) {
			return;
		}

		if (as_has_scheduled_action(self::$walker_hook_name)) {
			return;
		}

		as_schedule_single_action(time(), self::$walker_hook_name, [], 'WooMS');
	}


	/**
	 * Протолкнуть товар и все его вариации в ближайший батч обновления остатков
	 *
	 * Ставит флаг очереди на товар и на вариации, добавляет товар в список
	 * приоритетных родителей и запускает воркер остатков.
	 *
	 * @param int $product_id ID товара в WordPress
	 * @return bool true, если товар поставлен в очередь
	 */
	public static function push_to_stock_queue($product_id = 0)
	{
		if (empty($product_id)) {
			return false;
		}

		if (! self::is_enable()) {
			return false;
		}

		$product = wc_get_product($product_id);
		if (! $product || ! $product->is_type('variable')) {
			// В батче остатков участвуют только вариативные товары (batch_handler, tax_query)
			return false;
		}

		update_post_meta($product_id, self::$walker_hook_name, 1);

		foreach ($product->get_children() as $variation_id) {
			// Флаг ставим только на вариации с UUID: без него МС их не отдаст,
			// и такой флаг навсегда останется в батче
			if (get_post_meta($variation_id, 'wooms_id', true)) {
				update_post_meta($variation_id, self::$walker_hook_name, 1);
			}
		}

		$priority = get_transient(self::$priority_transient_key);
		if (! is_array($priority)) {
			$priority = [];
		}
		$priority[(int) $product_id] = (int) $product_id;
		set_transient(self::$priority_transient_key, $priority, HOUR_IN_SECONDS);

		self::restart_after_batch();

		return true;
	}


	/**
	 * Забирает список приоритетных родителей для ближайшего батча
	 *
	 * Список забирается и очищается сразу: если что-то пойдёт не так,
	 * товар останется в общей очереди по флагам и будет обработан позже.
	 *
	 * @return array Список ID родителей
	 */
	private static function get_priority_parent_ids()
	{
		$priority = get_transient(self::$priority_transient_key);
		if (! is_array($priority) || empty($priority)) {
			return [];
		}

		delete_transient(self::$priority_transient_key);

		$parent_ids = [];
		foreach (array_keys($priority) as $parent_id) {
			$product = wc_get_product($parent_id);
			if (! $product || ! $product->is_type('variable')) {
				continue;
			}
			// Те же условия, что и в обычной выборке батча
			if ('publish' !== $product->get_status()) {
				continue;
			}
			if ('hidden' === $product->get_catalog_visibility()) {
				continue;
			}
			$parent_ids[] = (int) $parent_id;
		}

		return $parent_ids;
	}


	/**
	 * get state data
	 */
	public static function get_state($key = '')
	{
		if (! $state = get_transient(self::$state_transient_key)) {
			$state = [];
			set_transient(self::$state_transient_key, $state);
		}

		if (empty($key)) {
			return $state;
		}

		if (empty($state[$key])) {
			return null;
		}

		return $state[$key];
	}


	public static function set_state($key, $value)
	{

		if (! $state = get_transient(self::$state_transient_key)) {
			$state = [];
		}

		if (is_array($state)) {
			$state[$key] = $value;
		} else {
			$state = [];
			$state[$key] = $value;
		}

		set_transient(self::$state_transient_key, $state);
	}


	/**
	 * add_warehouse_name_to_log_data
	 */
	public static function add_warehouse_name_to_log_data($data_log = [])
	{
		//if ( ! $warehouse_id = get_option( 'woomss_warehouse_id' ) ) {
		$warehouse_ids = get_option('woomss_warehouse_ids', []); // Получаем массив ID складов (или пустой массив, если опция не установлена)
		if (empty($warehouse_ids)) {
			return $data_log;
		}

		$warehouse_names = []; // Массив для хранения имен складов
		foreach ($warehouse_ids as $warehouse_id) {
			// Создаем уникальный ключ для transient, чтобы не было конфликтов
			$transient_key = 'wooms_warehouse_name_' . $warehouse_id;
			if (! $wh_name = get_transient($transient_key)) {
				$url = sprintf('entity/store/%s', $warehouse_id);
				$data = request($url);
				if (isset($data["name"])) {
					$wh_name = $data["name"];
					set_transient($transient_key, $wh_name, HOUR_IN_SECONDS);
				} else {
					$wh_name = 'Склад не найден'; // Или какое-то другое значение по умолчанию
				}
			}
			$warehouse_names[] = $wh_name;
		}

		//$data_log['name_wh'] = $wh_name;
		$data_log['name_wh'] = implode(', ', $warehouse_names);

		return $data_log;
	}

	/**
	 * add_filter_by_warehouse_id
	 */
	public static function assortment_add_filter_by_warehouse_id($filter)
	{
		//if ( ! $warehouse_id = get_option( 'woomss_warehouse_id' ) ) {
		$warehouse_ids = get_option('woomss_warehouse_ids');
		if (empty($warehouse_ids)) {
			return $filter;
		}
		foreach ($warehouse_ids as $key => $warehouse_id) {
			$filter[] = 'stockStore=' . \WooMS\get_api_url(sprintf('entity/store/%s', $warehouse_id));
		}

		return $filter;
	}


	/**
	 * Update stock for variation
	 */
	public static function update_variation(\WC_Product_Variation $variation, $data_api)
	{
		if (self::is_enable()) {
			$variation->update_meta_data(self::$walker_hook_name, 1);
			// Добавить установку флага родителю
			$parent_id = $variation->get_parent_id();
			if ($parent_id) {
				$parent = wc_get_product($parent_id);
				if ($parent && !$parent->get_meta(self::$walker_hook_name)) {
					$parent->update_meta_data(self::$walker_hook_name, 1);
					$parent->save();
				}
			}
		} else {
			$variation->set_catalog_visibility('visible');
			$variation->set_stock_status('instock');
			$variation->set_manage_stock(false);
			//$variation->set_status( 'publish' );
		}

		return $variation;
	}

	/**
	 * Update product
	 */
	public static function update_product($product, $data_api)
	{
		if (self::is_enable()) {
			$product->update_meta_data(self::$walker_hook_name, 1);
		} else {
			$product->set_catalog_visibility('visible');
			$product->set_stock_status('instock');
			$product->set_manage_stock(false);
			//$product->set_status( 'publish' );
		}

		return $product;
	}

	/**
	 * Settings UI
	 */
	public static function add_settings()
	{

		add_settings_section(
			'woomss_section_warehouses',
			'Склад и остатки',
			$callback = array(__CLASS__, 'display_woomss_section_warehouses'),
			'mss-settings'
		);

		register_setting('mss-settings', 'woomss_stock_sync_enabled');
		add_settings_field(
			$id = 'woomss_stock_sync_enabled',
			$title = 'Включить работу с остатками',
			$callback = array(__CLASS__, 'woomss_stock_sync_enabled_display'),
			$page = 'mss-settings',
			$section = 'woomss_section_warehouses'
		);

		add_settings_field(
			$id = 'stock_and_reserve',
			$title = 'Учитывать остатки с резервом',
			$callback = function ($args) {
				printf('<input type="checkbox" name="%s" value="1" %s />', $args['name'], $args['value']);
				echo '<p class="description">'
					. '⚠️ Внимание: название настройки может вводить в заблуждение.<br>'
					. '<strong>Включено</strong> — используется поле <code>quantity</code> (доступные остатки <em>за вычетом</em> резервов).<br>'
					. '<strong>Выключено</strong> — используется поле <code>stock</code> (все остатки <em>включая</em> резервы).'
					. '</p>';
			},
			$page = 'mss-settings',
			$section,
			$args = [
				'name' => get_config_name('stock_and_reserve'),
				'value' => checked(1, get_config('stock_and_reserve'), false),
			]
		);

		// register_setting( 'mss-settings', 'wooms_warehouse_count' );
		// add_settings_field(
		// 	$id = 'wooms_warehouse_count',
		// 	$title = 'Управление запасами на уровне товаров',
		// 	$callback = array( __CLASS__, 'display_wooms_warehouse_count' ),
		// 	$page = 'mss-settings',
		// 	$section = 'woomss_section_warehouses'
		// );

		// register_setting( 'mss-settings', 'wooms_stock_empty_backorder' );
		// add_settings_field(
		// 	$id = 'wooms_stock_empty_backorder',
		// 	$title = 'Разрешать предзаказ при 0 остатке',
		// 	$callback = array( __CLASS__, 'display_wooms_stock_empty_backorder' ),
		// 	$page = 'mss-settings',
		// 	$section = 'woomss_section_warehouses'
		// );

		self::add_setting_warehouse_id();
	}


	/**
	 * Display field: select warehouse
	 */
	public static function add_setting_warehouse_id()
	{
		//$option = 'woomss_warehouse_id';
		$option = 'woomss_warehouse_ids'; // Имя опции меняем на множественное число
		register_setting('mss-settings', $option);
		add_settings_field(
			$id = $option,
			$title = 'Учитывать остатки по складам', // Тоже меняем название
			$callback = function ($args) {

				$url = 'entity/store';
				$data = request($url);
				if (empty($data['rows'])) {
					echo 'Система не смогла получить список складов из МойСклад';
					return;
				}
				//$selected_wh = $args['value'];
				$selected_whs = (array) $args['value']; // Приводим к массиву, чтобы избежать ошибок, если значение не установлено 
?>

			<select class="wooms_select_warehouse" name="woomss_warehouse_ids[]" multiple style="height: 200px;">
				<option value="">По всем складам</option>
				<?php
				foreach ($data['rows'] as $row) :
					$selected = in_array($row['id'], $selected_whs) ? 'selected="selected"' : ''; // Проверяем, есть ли ID склада в массиве
					//printf( '<option value="%s" %s>%s</option>', $row['id'], selected( $row['id'], $selected_wh, false ), $row['name'] );
					printf('<option value="%s" %s>%s</option>', $row['id'], $selected, $row['name']);
				endforeach;
				?>
			</select>
			<p class="description"><small>Удерживайте Ctrl (Cmd на Mac), чтобы выбрать несколько складов.</small></p>
		<?php
			},
			$page = 'mss-settings',
			$section = 'woomss_section_warehouses',
			$args = [
				'key' => $option,
				'value' => get_option($option, []), // По умолчанию пустой массив
			]
		);
	}

	/**
	 *
	 */
	public static function display_woomss_section_warehouses()
	{
		?>
		<p>Данные опции позволяют настроить обмен данным по остаткам между складом и сайтом.</p>
		<ol>
			<li>Функционал обязательно нужно проверять на тестовом сайте. Он еще проходит обкатку. В случае проблем
				сообщайте в техподдержку
			</li>
			<li>После изменения этих опций, следует обязательно <a href="<?php echo admin_url('admin.php?page=moysklad') ?>"
					target="_blank">запускать обмен данными
					вручную</a>, чтобы статусы наличия продуктов обновились
			</li>
			<li>Перед включением опций, нужно настроить магазина на работу с <a
					href="<?php echo admin_url('admin.php?page=wc-settings&tab=products&section=inventory') ?>"
					target="_blank">Запасами</a></li>
		</ol>
	<?php
	}


	/**
	 * Display field
	 */
	public static function woomss_stock_sync_enabled_display()
	{
		$option = 'woomss_stock_sync_enabled';
		printf('<input type="checkbox" name="%s" value="1" %s />', $option, checked(1, get_option($option), false));
		echo '<p>При включении опции товары будут помечаться как в наличии или отсутствующие в зависимиости от числа остатков на складе</p>';
	}

	/**
	 * Display field
	 */
	public static function display_wooms_stock_empty_backorder()
	{
		$option = 'wooms_stock_empty_backorder';
		printf('<input type="checkbox" name="%s" value="1" %s />', $option, checked(1, get_option($option), false));
		echo '<p><small>Если включить опцию то система будет разрешать предзаказ при 0 остатках</small></p>';
	}


	/**
	 * Display field
	 */
	public static function display_wooms_warehouse_count()
	{
		$option = 'wooms_warehouse_count';
		printf('<input type="checkbox" name="%s" value="1" %s />', $option, checked(1, get_option($option), false));
		printf('<p><strong>Перед включением опции, убедитесь что верно настроено управление запасами в WooCommerce (на <a href="%s" target="_blank">странице настроек</a>).</strong></p>', admin_url('admin.php?page=wc-settings&tab=products&section=inventory'));
		echo "<p><small>Если включена, то будет показан остаток в количестве единиц продукта на складе. Если снять галочку - только наличие.</small></p>";
	}

	/**
	 * is_enable
	 */
	public static function is_enable()
	{
		if (get_option('woomss_stock_sync_enabled')) {
			return true;
		}

		return false;
	}

	/**
	 * display_state
	 */
	public static function display_state()
	{

		if (! self::is_enable()) {
			return;
		}

		$strings = [];

		if (as_next_scheduled_action(self::$walker_hook_name)) {
			$strings[] = sprintf('<strong>Статус:</strong> %s', 'Выполняется очередями в фоне');
		} else {
			$strings[] = sprintf('<strong>Статус:</strong> %s', 'в ожидании задач');
		}


		$strings[] = sprintf('Последняя успешная синхронизация: %s', Helper::get_timestamp_last_job_by_hook(self::$walker_hook_name)) ?? 'Нет данных';

		$strings[] = sprintf('Очередь задач: <a href="%s">открыть</a>', admin_url('admin.php?page=wc-status&tab=action-scheduler&s=wooms_assortment_sync&orderby=schedule&order=desc'));

		$strings[] = sprintf('Журнал обработки: <a href="%s">открыть</a>', admin_url('admin.php?page=wc-status&tab=logs&source=WooMS-ProductStocks'));

	?>
		<h2>Остатки</h2>
		<div class="wrap">

			<?php
			foreach ($strings as $string) {
				printf('<p>%s</p>', $string);
			}
			?>

		</div>

<?php

	}
}

ProductStocks::init();
