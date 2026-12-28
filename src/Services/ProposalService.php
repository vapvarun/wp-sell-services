<?php
/**
 * Proposal Service
 *
 * Business logic for vendor proposals on buyer requests.
 *
 * @package WPSellServices\Services
 * @since   1.0.0
 */

namespace WPSellServices\Services;

defined( 'ABSPATH' ) || exit;

/**
 * ProposalService class.
 *
 * @since 1.0.0
 */
class ProposalService {

	/**
	 * Proposal statuses.
	 */
	public const STATUS_PENDING   = 'pending';
	public const STATUS_ACCEPTED  = 'accepted';
	public const STATUS_REJECTED  = 'rejected';
	public const STATUS_WITHDRAWN = 'withdrawn';

	/**
	 * Contract types — vendor picks at proposal time.
	 *
	 * 'fixed'     = single payment, single delivery (existing flow).
	 * 'milestone' = phased plan; on acceptance the milestones are pre-created
	 *               as pending_payment sub-orders the buyer pays in lock-step.
	 */
	public const CONTRACT_TYPE_FIXED     = 'fixed';
	public const CONTRACT_TYPE_MILESTONE = 'milestone';

	/**
	 * Database table name.
	 *
	 * @var string
	 */
	private string $table;

	/**
	 * Allowed columns for ORDER BY.
	 *
	 * @var array<string>
	 */
	private array $allowed_order_columns = array(
		'id',
		'request_id',
		'vendor_id',
		'proposed_price',
		'proposed_days',
		'status',
		'created_at',
	);

	/**
	 * Validate ORDER BY column.
	 *
	 * @param string $column Column name.
	 * @return string Validated column name.
	 */
	private function validate_orderby( string $column ): string {
		$column = sanitize_key( $column );
		return in_array( $column, $this->allowed_order_columns, true ) ? $column : 'created_at';
	}

	/**
	 * Validate ORDER direction.
	 *
	 * @param string $order Order direction.
	 * @return string Validated order direction.
	 */
	private function validate_order( string $order ): string {
		$order = strtoupper( trim( $order ) );
		return in_array( $order, array( 'ASC', 'DESC' ), true ) ? $order : 'DESC';
	}

	/**
	 * Constructor.
	 */
	public function __construct() {
		global $wpdb;
		$this->table = $wpdb->prefix . 'wpss_proposals';
	}

	/**
	 * Submit a proposal.
	 *
	 * @param int                  $request_id Buyer request ID.
	 * @param int                  $vendor_id Vendor user ID.
	 * @param array<string, mixed> $data Proposal data.
	 * @return int|false|\WP_Error Proposal ID, false on failure, or a WP_Error
	 *                            (status 400) when the vendor authored the request.
	 */
	public function submit( int $request_id, int $vendor_id, array $data ): int|false|\WP_Error {
		global $wpdb;

		// Bidding is taking on new work: suspended, pending and rejected sellers are refused here so
		// every caller (AJAX, REST, Pro) inherits it. See wpss_vendor_status_block().
		$standing = wpss_vendor_status_block( $vendor_id );
		if ( $standing ) {
			return $standing;
		}

		// Check if request exists and is open.
		$request_service = new BuyerRequestService();
		$request         = $request_service->get( $request_id );

		if ( ! $request || $request->status !== BuyerRequestService::STATUS_OPEN ) {
			return false;
		}

		// A private offer takes one proposal: its own vendor's (wpss_send_private_offer()).
		if ( 'publish' !== get_post_status( $request_id ) && (int) get_post_meta( $request_id, '_wpss_private_offer_vendor', true ) !== $vendor_id ) {
			return false;
		}

		// A seller is still a buyer and may post requests; bidding on their own
		// is self-dealing (it notifies nobody and can convert to an order with
		// one party). Refused with a message rather than a bare false so the
		// AJAX and REST callers can say why.
		if ( $vendor_id === (int) get_post_field( 'post_author', $request_id ) ) {
			return new \WP_Error(
				'wpss_proposal_own_request',
				__( 'You cannot submit a proposal on your own request.', 'wp-sell-services' ),
				array( 'status' => 400 )
			);
		}

		// Check if vendor already submitted a proposal.
		if ( $this->vendor_has_proposed( $request_id, $vendor_id ) ) {
			return false;
		}

		// Validate required fields.
		if ( empty( $data['description'] ) ) {
			return false;
		}

		$bad_type = $this->refuse_contract_type( $data['contract_type'] ?? null );
		if ( $bad_type ) {
			return $bad_type;
		}

		// Contract type defaults to 'fixed'. Milestone proposals derive their
		// total price + total days from the milestone breakdown server-side
		// so the client cannot lie about the sum.
		$contract_type = isset( $data['contract_type'] ) && self::CONTRACT_TYPE_MILESTONE === $data['contract_type']
			? self::CONTRACT_TYPE_MILESTONE
			: self::CONTRACT_TYPE_FIXED;

		$milestones_json = null;
		$proposed_price  = 0.0;
		$proposed_days   = 0;

		if ( self::CONTRACT_TYPE_MILESTONE === $contract_type ) {
			$milestones = $this->normalize_milestones( $data['milestones'] ?? array() );
			if ( empty( $milestones ) ) {
				return false;
			}
			$milestones_json = wp_json_encode( $milestones );
			$proposed_price  = (float) array_sum( array_column( $milestones, 'amount' ) );
			$proposed_days   = (int) array_sum( array_column( $milestones, 'days' ) );
		} else {
			if ( empty( $data['price'] ) || (float) $data['price'] <= 0 ) {
				return false;
			}
			$proposed_price = (float) $data['price'];
			$proposed_days  = (int) ( $data['delivery_days'] ?? $request->delivery_days ) ?: 7;
		}

		$too_much = $this->refuse_amount( $request_id, $vendor_id, isset( $milestones ) ? array_column( $milestones, 'amount' ) : array( $proposed_price ) );
		if ( $too_much ) {
			return $too_much;
		}

		$proposal_data = array(
			'request_id'     => $request_id,
			'vendor_id'      => $vendor_id,
			'cover_letter'   => sanitize_textarea_field( $data['description'] ),
			'proposed_price' => $proposed_price,
			'proposed_days'  => $proposed_days,
			'contract_type'  => $contract_type,
			'milestones'     => $milestones_json,
			'status'         => self::STATUS_PENDING,
			'attachments'    => isset( $data['attachments'] ) ? wp_json_encode( $data['attachments'] ) : null,
			'created_at'     => current_time( 'mysql', true ),
		);

		$result = $wpdb->insert( $this->table, $proposal_data );

		if ( $result ) {
			$proposal_id = (int) $wpdb->insert_id;

			/**
			 * Fires when a proposal is submitted.
			 *
			 * @since 1.0.0
			 * @param int   $proposal_id Proposal ID.
			 * @param int   $request_id  Request ID.
			 * @param int   $vendor_id   Vendor user ID.
			 * @param array $data        Proposal data.
			 */
			do_action( 'wpss_proposal_submitted', $proposal_id, $request_id, $vendor_id, $proposal_data );

			return $proposal_id;
		}

		return false;
	}

	/**
	 * Get proposal by ID.
	 *
	 * @param int $proposal_id Proposal ID.
	 * @return object|null Proposal object or null.
	 */
	public function get( int $proposal_id ): ?object {
		global $wpdb;

		$proposal = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$this->table} WHERE id = %d",
				$proposal_id
			)
		);

		if ( $proposal ) {
			$proposal = $this->format_proposal( $proposal );
		}

		return $proposal;
	}

	/**
	 * Format proposal object.
	 *
	 * @param object $proposal Raw proposal object.
	 * @return object Formatted proposal.
	 */
	private function format_proposal( object $proposal ): object {
		$proposal->proposed_price = (float) $proposal->proposed_price;
		$proposal->proposed_days  = (int) $proposal->proposed_days;
		$proposal->attachments    = $proposal->attachments ? json_decode( $proposal->attachments, true ) : array();

		// Normalize new contract fields so callers can rely on a stable shape.
		$proposal->contract_type = $proposal->contract_type ?? self::CONTRACT_TYPE_FIXED;
		if ( self::CONTRACT_TYPE_MILESTONE !== $proposal->contract_type ) {
			$proposal->contract_type = self::CONTRACT_TYPE_FIXED;
		}
		$proposal->milestones = ! empty( $proposal->milestones ) && is_string( $proposal->milestones )
			? ( json_decode( $proposal->milestones, true ) ?: array() )
			: ( is_array( $proposal->milestones ?? null ) ? $proposal->milestones : array() );

		return $proposal;
	}

	/**
	 * Refuse a payment above the owner's maximum, or too small to pay, priced with tax the way the accepted order will be.
	 *
	 * @since 2.1.1
	 *
	 * @param int     $request_id Request ID.
	 * @param int     $vendor_id  Vendor user ID.
	 * @param float[] $amounts    One per payment: the price, or each phase. The maximum is per payment, not per contract.
	 * @return \WP_Error|null Refusal, or null when acceptable.
	 */
	private function refuse_amount( int $request_id, int $vendor_id, array $amounts ): ?\WP_Error {
		$buyer_id = (int) get_post_field( 'post_author', $request_id );

		foreach ( array( min( $amounts ), max( $amounts ) ) as $amount ) {
			// The amount first: a huge one cannot be taxed.
			$refusal = wpss_check_proposed_amount( (float) $amount, 'proposal' )
				?? wpss_check_proposed_amount( \WPSellServices\Checkout\CheckoutIntentService::price_line( 0, (float) $amount, 0.0, $vendor_id, $buyer_id )['total'], 'proposal' );
			if ( $refusal ) {
				return $refusal;
			}
		}

		return null;
	}

	/**
	 * A short mark for what a proposal offers: price, days, contract type, phases, description and files.
	 *
	 * Accepting sends back the mark the buyer was shown, so terms changed since then are never agreed unseen.
	 *
	 * @since 2.1.1
	 *
	 * @param object $proposal Proposal from get() or a list.
	 * @return string
	 */
	public static function terms_version( object $proposal ): string {
		return md5(
			(string) wp_json_encode(
				array(
					(float) $proposal->proposed_price,
					(int) $proposal->proposed_days,
					(string) $proposal->contract_type,
					$proposal->milestones,
					(string) ( $proposal->cover_letter ?? '' ),
					$proposal->attachments,
				)
			)
		);
	}

	/**
	 * Refuse a contract type we do not know: saved as fixed, it would drop the phases both sides agreed on.
	 *
	 * @since 2.1.1
	 *
	 * @param mixed $type Submitted type; null = not sent.
	 * @return \WP_Error|null Refusal, or null when acceptable.
	 */
	private function refuse_contract_type( $type ): ?\WP_Error {
		$types = array( self::CONTRACT_TYPE_FIXED, self::CONTRACT_TYPE_MILESTONE );

		return null === $type || in_array( $type, $types, true ) ? null : new \WP_Error(
			'wpss_invalid_contract_type',
			/* translators: %s: comma-separated list of allowed values */
			sprintf( __( 'Contract type must be one of: %s.', 'wp-sell-services' ), implode( ', ', $types ) ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Validate + normalize a vendor-submitted milestone breakdown.
	 *
	 * Rejects rows missing a title or with a non-positive amount — the buyer
	 * needs to see a real plan, not zero-amount placeholders. Returns a
	 * clean indexed array of associative entries:
	 *   [
	 *     [ 'title' => string, 'description' => string, 'deliverables' => string,
	 *       'amount' => float, 'days' => int ],
	 *     ...
	 *   ]
	 *
	 * Empty input → empty output. Caller decides whether to reject.
	 *
	 * @param mixed $raw Whatever the form / REST handler passed in.
	 * @return array<int, array<string, mixed>>
	 */
	private function normalize_milestones( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$out = array();
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$title  = isset( $row['title'] ) ? sanitize_text_field( (string) $row['title'] ) : '';
			$amount = isset( $row['amount'] ) ? (float) $row['amount'] : 0.0;
			if ( '' === $title || $amount <= 0 ) {
				continue;
			}
			$days  = isset( $row['days'] ) ? max( 0, (int) $row['days'] ) : 0;
			$out[] = array(
				'title'        => $title,
				'description'  => isset( $row['description'] ) ? sanitize_textarea_field( (string) $row['description'] ) : '',
				'deliverables' => isset( $row['deliverables'] ) ? sanitize_textarea_field( (string) $row['deliverables'] ) : '',
				'amount'       => $amount,
				'days'         => $days,
			);
		}

		return $out;
	}

	/**
	 * Update a proposal.
	 *
	 * @param int                  $proposal_id Proposal ID.
	 * @param array<string, mixed> $data Updated data.
	 * @return bool|\WP_Error True on success, or the refusal of an amount or contract type.
	 */
	public function update( int $proposal_id, array $data ): bool|\WP_Error {
		global $wpdb;

		$proposal = $this->get( $proposal_id );

		if ( ! $proposal || $proposal->status !== self::STATUS_PENDING ) {
			return false;
		}

		$bad_type = $this->refuse_contract_type( $data['contract_type'] ?? null );
		if ( $bad_type ) {
			return $bad_type;
		}

		$update_data = array();

		if ( isset( $data['description'] ) ) {
			$update_data['cover_letter'] = sanitize_textarea_field( $data['description'] );
		}

		// Contract type can be flipped while still pending. Switching from
		// milestone -> fixed clears the milestones JSON and uses the
		// supplied price / days; the reverse derives them from the new
		// breakdown the same way submit() does.
		if ( isset( $data['contract_type'] ) ) {
			$update_data['contract_type'] = self::CONTRACT_TYPE_MILESTONE === $data['contract_type']
				? self::CONTRACT_TYPE_MILESTONE
				: self::CONTRACT_TYPE_FIXED;
		}

		$effective_contract = $update_data['contract_type'] ?? $proposal->contract_type ?? self::CONTRACT_TYPE_FIXED;

		if ( self::CONTRACT_TYPE_MILESTONE === $effective_contract ) {
			if ( isset( $data['milestones'] ) ) {
				$milestones = $this->normalize_milestones( $data['milestones'] );
				if ( empty( $milestones ) ) {
					return false;
				}
				$update_data['milestones']     = wp_json_encode( $milestones );
				$update_data['proposed_price'] = (float) array_sum( array_column( $milestones, 'amount' ) );
				$update_data['proposed_days']  = (int) array_sum( array_column( $milestones, 'days' ) );
			}
		} else {
			// Fixed: clear any previous milestones and accept manual price / days.
			if ( isset( $data['contract_type'] ) ) {
				$update_data['milestones'] = null;
			}
			if ( isset( $data['price'] ) ) {
				if ( (float) $data['price'] <= 0 ) {
					return false;
				}
				$update_data['proposed_price'] = (float) $data['price'];
			}
			if ( isset( $data['delivery_days'] ) ) {
				$update_data['proposed_days'] = (int) $data['delivery_days'];
			}
		}

		// Switching the contract type turns several payments into one, so it is checked without a new price too.
		if ( isset( $update_data['proposed_price'] ) || $effective_contract !== ( $proposal->contract_type ?? self::CONTRACT_TYPE_FIXED ) ) {
			$too_much = $this->refuse_amount( (int) $proposal->request_id, (int) $proposal->vendor_id, isset( $milestones ) ? array_column( $milestones, 'amount' ) : array( (float) ( $update_data['proposed_price'] ?? $proposal->proposed_price ) ) );
			if ( $too_much ) {
				return $too_much;
			}
		}

		if ( isset( $data['attachments'] ) ) {
			$update_data['attachments'] = wp_json_encode( $data['attachments'] );
		}

		// Site clock, like created_at. Left to the column's ON UPDATE default
		// the row carries a UTC updated_at next to a site-local created_at.
		$update_data['updated_at'] = current_time( 'mysql', true );

		$result = $wpdb->update(
			$this->table,
			$update_data,
			array( 'id' => $proposal_id )
		);

		if ( $result !== false ) {
			/**
			 * Fires when a proposal is updated.
			 *
			 * @since 1.0.0
			 * @param int   $proposal_id Proposal ID.
			 * @param array $data        Updated data.
			 */
			do_action( 'wpss_proposal_updated', $proposal_id, $update_data );

			return true;
		}

		return false;
	}

	/**
	 * Accept a proposal.
	 *
	 * @deprecated 1.0.1 Use {@see BuyerRequestService::convert_to_order()} instead.
	 *
	 * The live accept flow creates a pending_payment order via
	 * BuyerRequestService::convert_to_order(), which is what the REST API
	 * (BuyerRequestsController::accept_proposal) calls. This method previously
	 * only updated the proposal status without creating an order, leaving the
	 * buyer-request flow incomplete. It is retained as a thin delegate so any
	 * external code (Pro plugin hooks, custom integrations) continues to work.
	 *
	 * @param int $proposal_id Proposal ID.
	 * @param int $buyer_id    Buyer user ID (must own the request).
	 * @return bool True on success.
	 */
	public function accept( int $proposal_id, int $buyer_id ): bool {
		_deprecated_function(
			__METHOD__,
			'1.0.1',
			'BuyerRequestService::convert_to_order()'
		);

		$proposal = $this->get( $proposal_id );

		if ( ! $proposal ) {
			return false;
		}

		// Verify buyer owns the request before delegating.
		$request_service = new BuyerRequestService();
		$request         = $request_service->get( $proposal->request_id );

		if ( ! $request || (int) $request->author_id !== $buyer_id ) {
			return false;
		}

		$result = $request_service->convert_to_order( (int) $proposal->request_id, $proposal_id );

		return ! empty( $result['success'] );
	}

	/**
	 * Reject a proposal.
	 *
	 * @param int    $proposal_id Proposal ID.
	 * @param int    $buyer_id Buyer user ID.
	 * @param string $reason Optional rejection reason.
	 * @return bool True on success.
	 */
	public function reject( int $proposal_id, int $buyer_id, string $reason = '' ): bool {
		global $wpdb;

		$proposal = $this->get( $proposal_id );

		if ( ! $proposal ) {
			return false;
		}

		// Verify buyer owns the request.
		$request_service = new BuyerRequestService();
		$request         = $request_service->get( $proposal->request_id );

		if ( ! $request || $request->author_id !== $buyer_id ) {
			return false;
		}

		$result = $wpdb->update(
			$this->table,
			array(
				'status'     => self::STATUS_REJECTED,
				'updated_at' => current_time( 'mysql', true ),
			),
			array(
				'id'     => $proposal_id,
				'status' => self::STATUS_PENDING,
			)
		);

		// A proposal already accepted, withdrawn or rejected is final: 0 rows means nothing changed.
		if ( $result ) {
			/**
			 * Fires when a proposal is rejected.
			 *
			 * @since 1.0.0
			 * @param int    $proposal_id Proposal ID.
			 * @param object $proposal    Proposal object.
			 * @param string $reason      Rejection reason.
			 */
			do_action( 'wpss_proposal_rejected', $proposal_id, $proposal, $reason );

			return true;
		}

		return false;
	}

	/**
	 * Withdraw a proposal.
	 *
	 * @param int $proposal_id Proposal ID.
	 * @param int $vendor_id Vendor user ID.
	 * @return bool True on success.
	 */
	public function withdraw( int $proposal_id, int $vendor_id ): bool {
		global $wpdb;

		$proposal = $this->get( $proposal_id );

		if ( ! $proposal || (int) $proposal->vendor_id !== $vendor_id ) {
			return false;
		}

		if ( $proposal->status !== self::STATUS_PENDING ) {
			return false;
		}

		$result = $wpdb->update(
			$this->table,
			array(
				'status'     => self::STATUS_WITHDRAWN,
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $proposal_id )
		);

		if ( $result !== false ) {
			/**
			 * Fires when a proposal is withdrawn.
			 *
			 * @since 1.0.0
			 * @param int    $proposal_id Proposal ID.
			 * @param object $proposal    Proposal object.
			 */
			do_action( 'wpss_proposal_withdrawn', $proposal_id, $proposal );

			return true;
		}

		return false;
	}

	/**
	 * Record the order a proposal produced.
	 *
	 * The proposals table has always carried an order_id column and every REST
	 * response publishes it — but no code path ever wrote it, so every consumer saw null
	 * forever and nothing could get from an accepted proposal to the order it
	 * created. Verified on 2026-08-01: proposals #16 and #17 both minted real
	 * orders (#61 and #106) while their order_id stayed NULL.
	 *
	 * The link was only recoverable by joining orders.platform_order_id back to
	 * the originating request, which is an inference, not a stored fact.
	 *
	 * @since 1.4.0
	 *
	 * @param int $proposal_id Proposal ID.
	 * @param int $order_id    Order minted from this proposal.
	 * @return bool True on success.
	 */
	public function link_order( int $proposal_id, int $order_id ): bool {
		global $wpdb;

		if ( $proposal_id <= 0 || $order_id <= 0 ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->update(
			$this->table,
			array(
				'order_id'   => $order_id,
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $proposal_id ),
			array( '%d', '%s' ),
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * Update proposal status directly.
	 *
	 * Use this for simple status updates without full accept/reject workflow.
	 *
	 * @param int    $proposal_id Proposal ID.
	 * @param string $status      New status.
	 * @return bool True on success.
	 */
	public function update_status( int $proposal_id, string $status ): bool {
		global $wpdb;

		$valid_statuses = array(
			self::STATUS_PENDING,
			self::STATUS_ACCEPTED,
			self::STATUS_REJECTED,
			self::STATUS_WITHDRAWN,
		);

		if ( ! in_array( $status, $valid_statuses, true ) ) {
			return false;
		}

		$result = $wpdb->update(
			$this->table,
			array(
				'status'     => $status,
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $proposal_id )
		);

		if ( false !== $result ) {
			/**
			 * Fires when a proposal status is updated.
			 *
			 * @since 1.0.0
			 * @param int    $proposal_id Proposal ID.
			 * @param string $status      New status.
			 */
			do_action( 'wpss_proposal_status_updated', $proposal_id, $status );

			return true;
		}

		return false;
	}

	/**
	 * Reject all other proposals for a request.
	 *
	 * @param int $request_id Request ID.
	 * @param int $except_id Proposal ID to exclude.
	 * @return void
	 */
	public function reject_other_proposals( int $request_id, int $except_id ): void {
		global $wpdb;

		// Read the losers BEFORE the update, so they can be told. This was a
		// bulk UPDATE and nothing else: every seller who lost the job had their
		// proposal flipped to rejected in silence, with no notification and no
		// email, even though reject() has fired wpss_proposal_rejected (which
		// EmailService listens to) since 1.0.0. Losing is part of bidding;
		// finding out only by re-reading the request is not.
		$rejected = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}wpss_proposals WHERE request_id = %d AND status = %s AND id != %d",
				$request_id,
				self::STATUS_PENDING,
				$except_id
			)
		);

		$wpdb->update(
			$this->table,
			array(
				'status'     => self::STATUS_REJECTED,
				'updated_at' => current_time( 'mysql', true ),
			),
			array(
				'request_id' => $request_id,
				'status'     => self::STATUS_PENDING,
			)
		);

		// The accepted one might have been updated, restore it.
		$wpdb->update(
			$this->table,
			array(
				'status'     => self::STATUS_ACCEPTED,
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $except_id )
		);

		foreach ( $rejected as $proposal ) {
			// Marks this as "not selected" rather than "rejected by the buyer".
			//
			// Deliberately a property on the proposal passed to the action, not a
			// second action name: `wpss_proposal_rejected` has been the event for
			// this since 1.0.0 and a listener in Pro or a customer's site must keep
			// firing. Adding a fourth argument would not reach EmailService either,
			// whose handler is registered with three.
			//
			// EmailService checks this and stays silent; NotificationService does
			// not, so every losing seller is still told in-app. See
			// EmailService::send_proposal_rejected() for the reasoning (owner
			// decision 2026-08-17: 200 proposals must not mean 199 emails).
			$proposal->wpss_not_selected = true;

			/**
			 * Fires when a proposal is rejected because another was hired.
			 *
			 * Same event as an explicit rejection, with an empty reason — the
			 * buyer did not write one, they simply picked someone else. The
			 * proposal object carries `wpss_not_selected = true` so a listener can
			 * tell the two apart; anything that treats them the same keeps working.
			 *
			 * @since 1.0.0
			 * @since 1.6.0 Proposal carries `wpss_not_selected`.
			 *
			 * @param int    $proposal_id Proposal ID.
			 * @param object $proposal    Proposal object.
			 * @param string $reason      Rejection reason (empty here).
			 */
			do_action( 'wpss_proposal_rejected', (int) $proposal->id, $proposal, '' );
		}
	}

	/**
	 * Get proposals for a request.
	 *
	 * @param int                  $request_id Request ID.
	 * @param array<string, mixed> $args Query arguments.
	 * @return array<object> Array of proposals.
	 */
	public function get_by_request( int $request_id, array $args = array() ): array {
		global $wpdb;

		$defaults = array(
			'status'   => '',
			'limit'    => 50,
			'offset'   => 0,
			'order_by' => 'created_at',
			'order'    => 'ASC',
		);

		$args = wp_parse_args( $args, $defaults );

		// Validate ORDER BY and ORDER against whitelist.
		$order_by = $this->validate_orderby( $args['order_by'] );
		$order    = $this->validate_order( $args['order'] );

		$where  = array( 'request_id = %d' );
		$values = array( $request_id );

		if ( $args['status'] ) {
			$where[]  = 'status = %s';
			$values[] = $args['status'];
		}

		$where_clause = implode( ' AND ', $where );
		$values[]     = $args['limit'];
		$values[]     = $args['offset'];

		$sql = $wpdb->prepare(
			"SELECT * FROM {$this->table}
			WHERE {$where_clause}
			ORDER BY {$order_by} {$order}, id {$order}
			LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$values
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql produced by $wpdb->prepare() above; static analyser can't trace through the local var.
		$proposals = $wpdb->get_results( $sql );

		return array_map( array( $this, 'format_proposal' ), $proposals );
	}

	/**
	 * Get proposals by vendor.
	 *
	 * @param int                  $vendor_id Vendor user ID.
	 * @param array<string, mixed> $args Query arguments.
	 * @return array<object> Array of proposals.
	 */
	public function get_by_vendor( int $vendor_id, array $args = array() ): array {
		global $wpdb;

		$defaults = array(
			'status'         => '',
			'limit'          => 20,
			'offset'         => 0,
			'order_by'       => 'created_at',
			'order'          => 'DESC',
			// True: only unanswered private offers past their end date. False: without them.
			'expired_offers' => null,
		);

		$args = wp_parse_args( $args, $defaults );

		// Validate ORDER BY and ORDER against whitelist.
		$order_by = $this->validate_orderby( $args['order_by'] );
		$order    = $this->validate_order( $args['order'] );

		$where  = array( 'vendor_id = %d' );
		$values = array( $vendor_id );

		if ( $args['status'] ) {
			$where[]  = 'status = %s';
			$values[] = $args['status'];
		}

		if ( null !== $args['expired_offers'] ) {
			$where[] = ( $args['expired_offers'] ? '' : 'NOT ' ) . '( ' . $this->expired_offer_sql( $vendor_id ) . ' )';
		}

		$where_clause = implode( ' AND ', $where );
		$values[]     = $args['limit'];
		$values[]     = $args['offset'];

		$sql = $wpdb->prepare(
			"SELECT * FROM {$this->table}
			WHERE {$where_clause}
			ORDER BY {$order_by} {$order}
			LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$values
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql produced by $wpdb->prepare() above; static analyser can't trace through the local var.
		$proposals = $wpdb->get_results( $sql );

		return array_map( array( $this, 'format_proposal' ), $proposals );
	}

	/**
	 * SQL for an unanswered private offer past its end date: wpss_private_offer_is_expired() for a list.
	 *
	 * Nothing closes the proposal row itself, so its status stays pending.
	 *
	 * @since 2.1.1
	 *
	 * @param int $vendor_id Vendor user ID.
	 * @return string Prepared condition.
	 */
	private function expired_offer_sql( int $vendor_id ): string {
		global $wpdb;

		return $wpdb->prepare(
			"status = %s AND request_id IN (
				SELECT o.post_id FROM {$wpdb->postmeta} o
				LEFT JOIN {$wpdb->postmeta} e ON e.post_id = o.post_id AND e.meta_key = '_wpss_expires_at'
				LEFT JOIN {$wpdb->postmeta} s ON s.post_id = o.post_id AND s.meta_key = '_wpss_status'
				WHERE o.meta_key = '_wpss_private_offer_vendor' AND o.meta_value = %s
				AND ( s.meta_value = %s OR ( e.meta_value <> '' AND e.meta_value < %s ) )
			)",
			self::STATUS_PENDING,
			(string) $vendor_id,
			BuyerRequestService::STATUS_EXPIRED,
			gmdate( 'Y-m-d H:i:s' )
		);
	}

	/**
	 * Count a vendor's unanswered private offers past their end date.
	 *
	 * @since 2.1.1
	 *
	 * @param int $vendor_id Vendor user ID.
	 * @return int
	 */
	public function count_expired_offers( int $vendor_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Condition prepared in expired_offer_sql().
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->table} WHERE vendor_id = %d AND ", $vendor_id ) . $this->expired_offer_sql( $vendor_id ) );
	}

	/**
	 * Count every proposal on a request, the same rows get_by_request() pages through.
	 *
	 * @since 1.9.3
	 *
	 * @param int $request_id Request ID.
	 * @return int
	 */
	public function count_by_request( int $request_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is the class property.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->table} WHERE request_id = %d", $request_id ) );
	}

	/**
	 * Check if vendor has already proposed to a request.
	 *
	 * @param int $request_id Request ID.
	 * @param int $vendor_id Vendor user ID.
	 * @return bool True if already proposed.
	 */
	public function vendor_has_proposed( int $request_id, int $vendor_id ): bool {
		global $wpdb;

		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$this->table}
				WHERE request_id = %d AND vendor_id = %d AND status != %s",
				$request_id,
				$vendor_id,
				self::STATUS_WITHDRAWN
			)
		);

		return (int) $count > 0;
	}

	/**
	 * Get vendor proposal for a request.
	 *
	 * @param int $request_id Request ID.
	 * @param int $vendor_id Vendor user ID.
	 * @return object|null Proposal object or null.
	 */
	public function get_vendor_proposal( int $request_id, int $vendor_id ): ?object {
		global $wpdb;

		$proposal = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$this->table}
				WHERE request_id = %d AND vendor_id = %d AND status != %s
				LIMIT 1",
				$request_id,
				$vendor_id,
				self::STATUS_WITHDRAWN
			)
		);

		if ( $proposal ) {
			$proposal = $this->format_proposal( $proposal );
		}

		return $proposal;
	}

	/**
	 * Count proposals by vendor.
	 *
	 * @param int $vendor_id Vendor user ID.
	 * @return array<string, int> Status counts.
	 */
	public function count_by_vendor( int $vendor_id ): array {
		global $wpdb;

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT status, COUNT(*) as count
				FROM {$this->table}
				WHERE vendor_id = %d
				GROUP BY status",
				$vendor_id
			)
		);

		$counts = array(
			self::STATUS_PENDING   => 0,
			self::STATUS_ACCEPTED  => 0,
			self::STATUS_REJECTED  => 0,
			self::STATUS_WITHDRAWN => 0,
			'total'                => 0,
		);

		foreach ( $results as $row ) {
			$counts[ $row->status ] = (int) $row->count;
			$counts['total']       += (int) $row->count;
		}

		return $counts;
	}

	/**
	 * Delete a proposal.
	 *
	 * @param int $proposal_id Proposal ID.
	 * @return bool True on success.
	 */
	public function delete( int $proposal_id ): bool {
		global $wpdb;

		$proposal = $this->get( $proposal_id );

		if ( ! $proposal ) {
			return false;
		}

		$result = $wpdb->delete(
			$this->table,
			array( 'id' => $proposal_id )
		);

		if ( $result ) {
			/**
			 * Fires when a proposal is deleted.
			 *
			 * @since 1.0.0
			 * @param int    $proposal_id Proposal ID.
			 * @param object $proposal    Proposal object.
			 */
			do_action( 'wpss_proposal_deleted', $proposal_id, $proposal );

			return true;
		}

		return false;
	}

	/**
	 * Get available statuses.
	 *
	 * @return array<string, string> Status slugs and labels.
	 */
	public static function get_statuses(): array {
		return array(
			self::STATUS_PENDING   => __( 'Pending', 'wp-sell-services' ),
			self::STATUS_ACCEPTED  => __( 'Accepted', 'wp-sell-services' ),
			self::STATUS_REJECTED  => __( 'Rejected', 'wp-sell-services' ),
			self::STATUS_WITHDRAWN => __( 'Withdrawn', 'wp-sell-services' ),
		);
	}
}
