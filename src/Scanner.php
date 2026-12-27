<?php
/**
 * Resumable, batched audit job.
 *
 * @package FeedMismatchChecker
 */

namespace RSFMC;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own scan table; rows change on every batch, so caching would serve stale progress.

/**
 * Import records into a private table in batches, then check them in separate AJAX requests.
 */
final class Scanner {

	const OPTION     = 'rsfmc_job';
	const SETTINGS   = 'rsfmc_settings';
	const DB_VERSION = '2';

	/**
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'rsfmc_items';
	}

	/**
	 * Create or update the table.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t       = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$t} (
				job_id varchar(32) NOT NULL,
				seq int(10) unsigned NOT NULL,
				feed_id varchar(191) NOT NULL DEFAULT '',
				store_id bigint(20) unsigned NOT NULL DEFAULT 0,
				severity varchar(10) NOT NULL DEFAULT '',
				feed longtext NULL,
				result longtext NULL,
				PRIMARY KEY  (job_id,seq),
				KEY job_store (job_id,store_id),
				KEY job_result (job_id,severity,seq)
			) {$charset};"
		);
		// The pre-directory release used another folder. Leave its data intact for rollback.
		if ( ! get_option( 'rsfmc_db_version' ) && '1' === get_option( 'fmc_db_version' ) ) {
			$legacy = get_option( 'fmc_settings' );
			if ( is_array( $legacy ) ) {
				add_option( self::SETTINGS, $legacy, '', false );
			}
			$job = get_option( 'fmc_job' );
			if ( isset( $job['id'], $job['status'], $job['total'] ) && ! self::job() ) {
				$copied = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i SELECT * FROM %i WHERE job_id = %s', $t, $wpdb->prefix . 'fmc_items', $job['id'] ) );
				if ( false === $copied ) {
					return;
				}
				add_option( self::OPTION, $job, '', false );
			}
		}
		update_option( 'rsfmc_db_version', self::DB_VERSION, false );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function settings() {
		$d = array(
			'feed_url'   => '',
			'match_mode' => Matcher::MODE_AUTO,
			'prefix'     => '',
			'suffix'     => '',
			'tax_mode'   => Reconciler::TAX_AUTO,
			'check_page' => 0,
			'check_images' => 0,
		);
		$s = get_option( self::SETTINGS, array() );
		// Remember matching settings only. A previous selection is not consent for a new scan.
		if ( is_array( $s ) ) {
			unset( $s['check_page'], $s['check_images'] );
		}
		return array_merge( $d, is_array( $s ) ? $s : array() );
	}

	/**
	 * @param array<string,mixed> $in Raw input.
	 * @return array<string,mixed>
	 */
	public static function saveSettings( array $in ) {
		$s = self::parseSettings( $in );
		update_option( self::SETTINGS, $s, false );
		return $s;
	}

	/** Validate form settings without changing the last successful import. */
	public static function parseSettings( array $in ) {
		$s = array(
			'feed_url'   => isset( $in['feed_url'] ) ? esc_url_raw( trim( wp_unslash( $in['feed_url'] ) ), array( 'http', 'https' ) ) : '',
			'match_mode' => isset( $in['match_mode'] ) && in_array( $in['match_mode'], array( 'auto', 'id', 'sku' ), true ) ? $in['match_mode'] : 'auto',
			'prefix'     => isset( $in['prefix'] ) ? substr( sanitize_text_field( wp_unslash( $in['prefix'] ) ), 0, 40 ) : '',
			'suffix'     => isset( $in['suffix'] ) ? substr( sanitize_text_field( wp_unslash( $in['suffix'] ) ), 0, 40 ) : '',
			'tax_mode'   => isset( $in['tax_mode'] ) && in_array( $in['tax_mode'], array( 'auto', 'incl', 'excl' ), true ) ? $in['tax_mode'] : 'auto',
			'check_page' => 0,
			'check_images' => 0,
		);
		return $s;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function job() {
		$j = get_option( self::OPTION );
		return is_array( $j ) ? $j : null;
	}

	/**
	 * @param array<string,mixed> $j Job.
	 */
	private static function saveJob( array $j ) {
		update_option( self::OPTION, $j, false );
	}

	/**
	 * Remove the current job and its rows.
	 */
	public static function clear() {
		self::cancelImport();
		global $wpdb;
		$j = self::job();
		if ( $j ) {
			$wpdb->delete( self::table(), array( 'job_id' => $j['id'] ) );
		}
		delete_option( self::OPTION );
		$settings = self::settings();
		$settings['feed_url'] = '';
		update_option( self::SETTINGS, $settings, false );
	}

	const PENDING = 'rsfmc_import';
	const EXPIRE = 'rsfmc_expire_import';

	/** Start an import. The previous report stays available until a new preview is ready. */
	public static function start( $path, $source, array $settings ) {
		self::cancelImport();
		$job = array(
			'id' => wp_generate_password( 20, false, false ),
			'source' => $source, 'created' => time(), 'now' => time(), 'settings' => $settings,
			'total' => 0, 'done' => 0, 'status' => 'importing', 'position' => 0, 'offset' => 0,
			'warnings' => array(), 'warning_count' => 0,
		);
		try {
			return self::readBatch( $job, $path );
		} catch ( \Throwable $e ) {
			self::discard( $job );
			throw $e;
		} finally {
			wp_delete_file( $path );
		}
	}

	/** Only the random import id crosses the AJAX boundary. Never accept paths from a client. */
	public static function resumeImport( $id, $position = null ) {
		$job = get_option( self::PENDING );
		if ( ! $job || $job['id'] !== $id || ( null !== $position && $job['position'] !== $position ) ) {
			throw new \RuntimeException( esc_html__( 'This import has expired. Start a new check.', 'reliascrape-feed-mismatch-checker' ) );
		}
		try {
			return self::readBatch( $job, $job['file'] );
		} catch ( \Throwable $e ) {
			self::cancelImport( $id );
			throw $e;
		}
	}

	public static function cancelImport( $id = '' ) {
		$job = get_option( self::PENDING );
		if ( $job && ( '' === $id || $id === $job['id'] ) ) {
			self::discard( $job );
			delete_option( self::PENDING );
		}
	}

	private static function discard( $job ) {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'job_id' => $job['id'] ) );
		self::releaseFile( $job );
	}

	private static function releaseFile( $job ) {
		if ( isset( $job['file'] ) ) {
			wp_delete_file( $job['file'] );
			wp_clear_scheduled_hook( self::EXPIRE, array( $job['id'] ) );
		}
	}

	/** Keep only interrupted imports on disk, outside the site and with private permissions. */
	private static function stash( $path, $id ) {
		$dir = realpath( sys_get_temp_dir() );
		$error = __( 'No private temporary storage available. Try a smaller feed.', 'reliascrape-feed-mismatch-checker' );
		if ( ! $dir || ! wp_is_writable( $dir ) ) {
			throw new \RuntimeException( esc_html( $error ) );
		}
		foreach ( array( ABSPATH, WP_CONTENT_DIR, isset( $_SERVER['DOCUMENT_ROOT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) : '' ) as $root ) {
			if ( $root && realpath( $root ) && 0 === strpos( trailingslashit( $dir ), trailingslashit( realpath( $root ) ) ) ) {
				throw new \RuntimeException( esc_html( $error ) );
			}
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions -- tempnam creates a private file atomically without loading the feed into memory.
		$file = tempnam( $dir, 'rsfmc-' );
		if ( ! $file || dirname( $file ) !== $dir || ! copy( $path, $file ) || ! wp_schedule_single_event( time() + HOUR_IN_SECONDS, self::EXPIRE, array( $id ) ) ) {
			if ( $file ) {
				wp_delete_file( $file );
			}
			throw new \RuntimeException( esc_html( $error ) );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions
		return $file;
	}

	private static function flushRows( $values ) {
		global $wpdb;
		if ( ! $values ) {
			return;
		}
		$count = count( $values ) / 4;
		$sql = 'INSERT INTO %i (job_id,seq,feed_id,feed) VALUES ' . implode( ',', array_fill( 0, $count, '(%s,%d,%s,%s)' ) );
		$written = $wpdb->query( $wpdb->prepare( $sql, array_merge( array( self::table() ), $values ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- generated placeholders only.
		if ( $written !== $count ) {
			throw new \RuntimeException( esc_html__( 'Could not store the feed. Check database limits and try again.', 'reliascrape-feed-mismatch-checker' ) );
		}
	}

	private static function readBatch( $job, $path ) {
		global $wpdb;
		$parser = new FeedParser( wp_timezone(), get_woocommerce_currency() );
		$deadline = microtime( true ) + 4;
		$values = array();
		$bytes = 0;
		$more = false;
		foreach ( $parser->rows( $path, $job['position'], $job['offset'] ) as $item ) {
			if ( $item ) {
				if ( $job['total'] >= FeedParser::MAX_ITEMS ) {
					throw new \RuntimeException( esc_html__( 'Split this feed into files of up to 200,000 items.', 'reliascrape-feed-mismatch-checker' ) );
				}
				$json = wp_json_encode( self::pack( $item ) );
				if ( false === $json ) {
					throw new \RuntimeException( esc_html__( 'A feed row could not be encoded.', 'reliascrape-feed-mismatch-checker' ) );
				}
				array_push( $values, $job['id'], ++$job['total'], substr( $item->id, 0, 191 ), $json );
				$bytes += strlen( $json );
				if ( count( $values ) >= 1000 || $bytes >= 524288 ) {
					self::flushRows( $values );
					$values = array();
					$bytes = 0;
				}
			}
			if ( $parser->position - $job['position'] >= 5000 || microtime( true ) >= $deadline ) {
				$more = true;
				break;
			}
		}
		self::flushRows( $values );
		$job['warnings'] = array_slice( array_merge( $job['warnings'], $parser->warnings ), 0, 20 );
		$job['warning_count'] += $parser->warningCount;
		$job['format'] = $parser->format;
		if ( $more ) {
			$job['position'] = $parser->position;
			$job['offset'] = $parser->offset;
			if ( ! isset( $job['file'] ) ) {
				$job['file'] = self::stash( $path, $job['id'] );
			}
			if ( ! update_option( self::PENDING, $job, false ) ) {
				self::releaseFile( $job );
				throw new \RuntimeException( esc_html__( 'Could not save import progress.', 'reliascrape-feed-mismatch-checker' ) );
			}
			return $job;
		}
		if ( ! $job['total'] ) {
			throw new \RuntimeException( esc_html__( 'The feed has no items with an id.', 'reliascrape-feed-mismatch-checker' ) );
		}
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT feed_id FROM %i WHERE job_id = %s ORDER BY seq LIMIT 200', self::table(), $job['id'] ) );
		$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT feed FROM %i WHERE job_id = %s ORDER BY seq LIMIT 10', self::table(), $job['id'] ) );
		if ( count( $rows ) !== min( 10, $job['total'] ) ) {
			throw new \RuntimeException( esc_html__( 'Unable to load the preview.', 'reliascrape-feed-mismatch-checker' ) );
		}
		$job['suggested_prefix'] = '' === $job['settings']['prefix'] ? Matcher::suggestPrefix( $ids ) : '';
		$job['preview'] = self::preview( array_map( array( __CLASS__, 'unpack' ), $rows ), $job['settings'] );
		self::releaseFile( $job );
		unset( $job['file'], $job['position'], $job['offset'] );
		$job['status'] = 'preview';
		$previous = self::job();
		if ( ! update_option( self::OPTION, $job, false ) ) {
			throw new \RuntimeException( esc_html__( 'Could not save the preview.', 'reliascrape-feed-mismatch-checker' ) );
		}
		update_option( self::SETTINGS, $job['settings'], false );
		delete_option( self::PENDING );
		if ( $previous ) {
			self::discard( $previous );
		}
		return $job;
	}

	/**
	 * Re-run the mapping preview after the merchant changes matching settings.
	 *
	 * @param array<string,mixed> $settings Settings.
	 * @return array<string,mixed>|null
	 */
	public static function remap( array $settings ) {
		global $wpdb;
		$job = self::job();
		if ( ! $job || 'preview' !== $job['status'] ) {
			return $job;
		}
		$rows  = $wpdb->get_col( $wpdb->prepare( 'SELECT feed FROM %i WHERE job_id = %s ORDER BY seq LIMIT 10', self::table(), $job['id'] ) );
		$items = array_map( array( __CLASS__, 'unpack' ), $rows );
		$job['settings']         = $settings;
		update_option( self::SETTINGS, $settings, false );
		$job['preview']          = self::preview( $items, $settings );
		$job['suggested_prefix'] = '';
		self::saveJob( $job );
		return $job;
	}

	/**
	 * @param FeedItem[]          $items    Items.
	 * @param array<string,mixed> $settings Settings.
	 * @return array<int,array<string,string>>
	 */
	private static function preview( array $items, array $settings ) {
		$m   = new Matcher( new WcCatalog(), $settings['match_mode'], $settings['prefix'], $settings['suffix'] );
		$out = array();
		foreach ( $items as $it ) {
			$r     = $m->match( $it->id );
			$out[] = array(
				'feed_id' => $it->id,
				'title'   => $it->title,
				'by'      => $r->by,
				'store'   => $r->item ? sprintf( '#%d %s%s', $r->item->id, $r->item->name, '' !== $r->item->sku ? ' (' . $r->item->sku . ')' : '' ) : $r->note,
			);
		}
		return $out;
	}

	/**
	 * Process the next batch.
	 *
	 * @param float $budget Seconds to spend.
	 * @param array $checks Opt-in flags from the current request only.
	 * @return array<string,mixed> Job.
	 */
	public static function step( $budget = 12.0, array $checks = array() ) {
		global $wpdb;
		$job = self::job();
		if ( ! $job || 'done' === $job['status'] ) {
			return $job;
		}
		$job['status'] = 'running';
		$s         = $job['settings'];
		// Never use persisted flags, including on jobs started before the upgrade.
		$s['check_page']   = ! empty( $checks['check_page'] );
		$s['check_images'] = ! empty( $checks['check_images'] );
		$tz        = wp_timezone();
		$catalog   = new WcCatalog();
		$matcher   = new Matcher( $catalog, $s['match_mode'], $s['prefix'], $s['suffix'] );
		$rec       = new Reconciler( (int) $job['now'], get_woocommerce_currency(), $s['tax_mode'], home_url( '/' ), $tz );
		$t         = self::table();
		$start     = microtime( true );
		$pages     = array();
		$imgCache  = array();
		$limit     = ( $s['check_page'] || ! empty( $s['check_images'] ) ) ? 20 : 200;
		if ( ! isset( $job['img'] ) ) {
			$job['img'] = array( 'checked' => 0, 'small' => 0, 'below_recommended' => 0, 'unreachable' => 0 );
		}

		while ( microtime( true ) - $start < $budget ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT seq, feed FROM %i WHERE job_id = %s AND result IS NULL AND feed IS NOT NULL ORDER BY seq LIMIT %d', $t, $job['id'], $limit ) );
			if ( ! $rows ) {
				self::finish( $job, $catalog );
				return self::job();
			}
			foreach ( $rows as $r ) {
				$item = self::unpack( $r->feed );
				$m    = $matcher->match( $item->id );
				$page = null;
				if ( $s['check_page'] && $m->item && 'variable' !== $m->item->type ) {
					$url = '' !== $item->link ? $item->link : $m->item->url;
					if ( ! isset( $pages[ $url ] ) ) {
						$pages[ $url ] = Http::page( $url );
					}
					$page = $pages[ $url ];
				}
				$images = null;
				if ( empty( $s['check_images'] ) && ( '' !== $item->image || $item->additionalImages ) ) {
					$job['skipped_images'] = 1 + ( $job['skipped_images'] ?? 0 );
				}
				if ( ! empty( $s['check_images'] ) ) {
					$images = array();
					foreach ( array_merge( array( $item->image ), $item->additionalImages ) as $k => $url ) {
						if ( '' === $url ) {
							continue;
						}
						if ( ! isset( $imgCache[ $url ] ) ) {
							$imgCache[ $url ] = Http::imageSize( $url );
						}
						$images[ $url ] = $imgCache[ $url ];
						if ( 0 === $k ) {
							$info = $imgCache[ $url ];
							++$job['img']['checked'];
							if ( 'ok' === $info->status && ( $info->width < Reconciler::IMAGE_MIN || $info->height < Reconciler::IMAGE_MIN ) ) {
								++$job['img']['small'];
							} elseif ( 'ok' === $info->status && ( $info->width < Reconciler::IMAGE_RECOMMENDED || $info->height < Reconciler::IMAGE_RECOMMENDED ) ) {
								++$job['img']['below_recommended'];
							} elseif ( 'ok' !== $info->status ) {
								++$job['img']['unreachable'];
							}
						}
					}
				}
				$row = $rec->check( $item, $m, $page, $images );
				$wpdb->update(
					$t,
					array(
						'result'   => wp_json_encode( self::rowArray( $row ) ),
						'store_id' => $m->item ? $m->item->id : 0,
						'severity' => $row->severity(),
					),
					array( 'job_id' => $job['id'], 'seq' => (int) $r->seq )
				);
				++$job['done'];
				if ( microtime( true ) - $start >= $budget ) {
					break;
				}
			}
		}
		self::saveJob( $job );
		return $job;
	}

	/**
	 * Add duplicate-id and missing-from-feed rows and close the job.
	 *
	 * @param array<string,mixed> $job     Job.
	 * @param WcCatalog           $catalog Catalog.
	 */
	private static function finish( array $job, WcCatalog $catalog ) {
		global $wpdb;
		$t   = self::table();
		$seq = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(seq) FROM %i WHERE job_id = %s', $t, $job['id'] ) );

		$dups = $wpdb->get_results( $wpdb->prepare( 'SELECT feed_id, GROUP_CONCAT(seq ORDER BY seq) AS seqs FROM %i WHERE job_id = %s AND feed IS NOT NULL GROUP BY BINARY feed_id HAVING COUNT(*) > 1', $t, $job['id'] ) );
		foreach ( $dups as $d ) {
			$row = Reconciler::duplicateRow( $d->feed_id, array_map( 'intval', explode( ',', $d->seqs ) ) );
			$wpdb->insert( $t, array( 'job_id' => $job['id'], 'seq' => ++$seq, 'feed_id' => substr( $d->feed_id, 0, 191 ), 'severity' => Issue::ERROR, 'result' => wp_json_encode( self::rowArray( $row ) ) ) );
		}

		$matched = array_flip( array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT store_id FROM %i WHERE job_id = %s AND store_id > 0', $t, $job['id'] ) ) ) );
		$missing = 0;
		$catalog->freeMemory();
		foreach ( $catalog->sellableIds() as $id ) {
			if ( isset( $matched[ $id ] ) ) {
				continue;
			}
			if ( $missing >= 5000 ) {
				$job['missing_truncated'] = true;
				break;
			}
			// A feed listing the variable parent covers none of its variations, so they stay "missing".
			$item = $catalog->byId( $id );
			if ( ! $item || ! $item->public ) {
				continue;
			}
			$row = Reconciler::missingRow( $item );
			$wpdb->insert( $t, array( 'job_id' => $job['id'], 'seq' => ++$seq, 'store_id' => $id, 'severity' => Issue::NOTICE, 'result' => wp_json_encode( self::rowArray( $row ) ) ) );
			++$missing;
		}
		$job['missing']  = $missing;
		$job['status']   = 'done';
		$job['finished'] = time();
		self::saveJob( $job );
	}

	/**
	 * Report rows.
	 *
	 * @param string $severity Filter ('' = all with issues, 'all' = everything).
	 * @param string $code     Issue code filter.
	 * @param int    $limit    Max rows.
	 * @return array<int,array<string,mixed>>
	 */
	public static function rows( $severity = '', $code = '', $limit = 0 ) {
		return iterator_to_array( self::report( $severity, $code, $limit ), false );
	}

	/** Keep CSV export and counts bounded even when every product has an issue. */
	private static function results( $job_id, $severity ) {
		global $wpdb;
		$levels = array( 'error', 'warning', 'notice' );
		if ( in_array( $severity, $levels, true ) ) {
			// Rows are indexed by their highest severity but can also contain lesser issues.
			$levels = array_slice( $levels, 0, array_search( $severity, $levels, true ) + 1 );
		} elseif ( 'all' === $severity ) {
			$levels[] = '';
		}
		foreach ( $levels as $level ) {
			$after = 0;
			do {
				$batch = $wpdb->get_results( $wpdb->prepare( 'SELECT seq, result FROM %i WHERE job_id = %s AND severity = %s AND seq > %d AND result IS NOT NULL ORDER BY seq LIMIT 250', self::table(), $job_id, $level, $after ) );
				foreach ( $batch as $row ) {
					$after = (int) $row->seq;
					yield $row->result;
				}
			} while ( count( $batch ) === 250 );
		}
	}

	public static function report( $severity = '', $code = '', $limit = 0 ) {
		$job = self::job();
		if ( ! $job ) {
			return;
		}
		$count = 0;
		foreach ( self::results( $job['id'], $severity ) as $json ) {
			$r = json_decode( $json, true );
			if ( ! is_array( $r ) ) {
				continue;
			}
			if ( in_array( $severity, array( 'error', 'warning', 'notice' ), true ) ) {
				$r['issues'] = array_values( array_filter( $r['issues'], function ( $i ) use ( $severity ) { return $i['severity'] === $severity; } ) );
				if ( ! $r['issues'] ) {
					continue;
				}
			}
			if ( '' !== $code ) {
				$r['issues'] = array_values( array_filter( $r['issues'], function ( $i ) use ( $code ) { return $i['code'] === $code; } ) );
				if ( ! $r['issues'] ) {
					continue;
				}
			}
			yield $r;
			if ( $limit > 0 && ++$count >= $limit ) {
				break;
			}
		}
	}

	/**
	 * Counts for the summary.
	 *
	 * @return array{severity:array<string,int>,codes:array<string,int>,pages:array<string,int>}
	 */
	public static function summary() {
		$sev   = array( 'error' => 0, 'warning' => 0, 'notice' => 0, 'clean' => 0 );
		$codes = array();
		$pages = array();
		foreach ( self::report( 'all' ) as $r ) {
			if ( ! $r['issues'] ) {
				++$sev['clean'];
			}
			if ( '' !== $r['feed_id'] ) {
				$pages[ $r['page'] ] = isset( $pages[ $r['page'] ] ) ? $pages[ $r['page'] ] + 1 : 1;
			}
			foreach ( $r['issues'] as $i ) {
				++$sev[ $i['severity'] ];
				$codes[ $i['code'] ] = isset( $codes[ $i['code'] ] ) ? $codes[ $i['code'] ] + 1 : 1;
			}
		}
		arsort( $codes );
		return array( 'severity' => $sev, 'codes' => $codes, 'pages' => $pages );
	}

	/**
	 * @param FeedItem $it Item.
	 * @return array<string,mixed>
	 */
	public static function pack( FeedItem $it ) {
		$m = function ( $x ) {
			return null === $x ? null : array( $x->cents, $x->currency );
		};
		return array(
			'id' => $it->id, 'g' => $it->groupId, 't' => $it->title, 'l' => $it->link,
			'p' => $m( $it->price ), 's' => $m( $it->salePrice ), 'w' => $it->saleWindow,
			'a' => $it->availability, 'ar' => $it->availabilityRaw, 'k' => $it->sku, 'n' => $it->line,
			'i' => $it->image, 'ai' => $it->additionalImages,
		);
	}

	/**
	 * @param string $json Packed JSON.
	 * @return FeedItem
	 */
	public static function unpack( $json ) {
		$a  = json_decode( $json, true );
		$m  = function ( $x ) {
			return is_array( $x ) ? new Money( $x[0], $x[1] ) : null;
		};
		$it = new FeedItem();
		$it->id              = (string) $a['id'];
		$it->groupId         = (string) $a['g'];
		$it->title           = (string) $a['t'];
		$it->link            = (string) $a['l'];
		$it->price           = $m( $a['p'] );
		$it->salePrice       = $m( $a['s'] );
		$it->saleWindow      = is_array( $a['w'] ) ? array( (int) $a['w'][0], (int) $a['w'][1] ) : null;
		$it->availability    = (string) $a['a'];
		$it->availabilityRaw = (string) $a['ar'];
		$it->sku             = (string) $a['k'];
		$it->line            = (int) $a['n'];
		$it->image           = isset( $a['i'] ) ? (string) $a['i'] : '';
		$it->additionalImages = isset( $a['ai'] ) && is_array( $a['ai'] ) ? $a['ai'] : array();
		return $it;
	}

	/**
	 * @param Row $row Row.
	 * @return array<string,mixed>
	 */
	public static function rowArray( Row $row ) {
		return array(
			'feed_id'  => $row->feedId,
			'store_id' => $row->storeId,
			'by'       => $row->matchedBy,
			'title'    => $row->title,
			'url'      => $row->url,
			'page'     => $row->page,
			'severity' => $row->severity(),
			'issues'   => array_map(
				function ( Issue $i ) {
					return array(
						'code' => $i->code, 'severity' => $i->severity, 'field' => $i->field,
						'feed' => $i->feed, 'store' => $i->store, 'page' => $i->page,
						'cause' => $i->cause, 'action' => $i->action,
					);
				},
				$row->issues
			),
		);
	}
}
