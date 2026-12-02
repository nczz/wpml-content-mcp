<?php

declare(strict_types=1);

namespace WpmlContentMcp;

final class Abilities {
	private static ?Policy $policy = null;
	private static ?PackageBuilder $packages = null;
	private static ?AuditService $audit = null;
	private static ?ProposalService $proposals = null;

	/** @return string[] */
	public static function names(): array {
		return array_map(
			static fn( string $name ): string => 'wpml-content/' . $name,
			array( 'list-post-types', 'list-languages', 'search', 'get', 'prepare', 'create-proposal', 'validate-proposal', 'apply-proposal', 'set-status', 'list-audit', 'get-audit', 'restore-audit' )
		);
	}

	public static function register_category(): void {
		wp_register_ability_category( 'wpml-content', array( 'label' => 'WPML Content', 'description' => 'Audited WordPress content editing, WPML translation, publishing, and restore workflows.' ) );
	}

	public static function register(): void {
		self::ability( 'list-post-types', 'List post types', 'Discover every CPT available to the current user and whether WPML translates it.', array(), array(), static fn( array $input ) => self::packages()->post_types(), true );
		self::ability( 'list-languages', 'List WPML languages', 'List WPML language codes and active or hidden state.', array(), array(), static fn( array $input ) => self::packages()->languages(), true );
		self::ability(
			'search',
			'Search content',
			'Search across allowed WordPress post types and WPML languages. Omit post_type to search all allowed CPTs.',
			array(
				'post_type' => array( 'type' => 'string' ),
				'search' => array( 'type' => 'string', 'default' => '' ),
				'language' => array( 'type' => 'string' ),
				'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20 ),
			),
			array(),
			static fn( array $input ) => self::packages()->search( $input ),
			true
		);
		self::ability( 'get', 'Get content', 'Read content, editable segments, segment labels, and its WPML relationship.', array( 'post_id' => self::post_id_schema() ), array( 'post_id' ), static fn( array $input ) => self::packages()->describe( (int) $input['post_id'] ), true );
		self::ability(
			'prepare',
			'Prepare edit or translation',
			'Build the authoritative source_edit or translation package. Always use the returned segment IDs unchanged.',
			array(
				'mode' => array( 'type' => 'string', 'enum' => array( 'source_edit', 'translation' ) ),
				'post_id' => self::post_id_schema(),
				'target_language' => array( 'type' => 'string', 'minLength' => 2, 'maxLength' => 16 ),
			),
			array( 'mode', 'post_id' ),
			static fn( array $input ) => self::packages()->prepare( (string) $input['mode'], (int) $input['post_id'], isset( $input['target_language'] ) ? (string) $input['target_language'] : null ),
			true
		);
		self::ability(
			'create-proposal',
			'Create proposal',
			'Stage an edit or WPML translation without changing content. Structural differences are warnings unless strict mode is configured.',
			array(
				'mode' => array( 'type' => 'string', 'enum' => array( 'source_edit', 'translation' ) ),
				'post_id' => self::post_id_schema(),
				'target_language' => array( 'type' => 'string', 'minLength' => 2, 'maxLength' => 16 ),
				'segments' => array( 'type' => 'object', 'additionalProperties' => array( 'type' => 'string' ) ),
				'idempotency_key' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 100 ),
			),
			array( 'mode', 'post_id', 'segments', 'idempotency_key' ),
			static fn( array $input ) => self::proposals()->create( $input ),
			false
		);
		self::ability( 'validate-proposal', 'Validate proposal', 'Recheck content hashes, policy, WPML job state, and structure before apply.', array( 'proposal_id' => self::uuid_schema() ), array( 'proposal_id' ), static fn( array $input ) => self::proposals()->validate( (string) $input['proposal_id'] ), true );
		self::ability( 'apply-proposal', 'Apply proposal', 'Apply an audited source edit or WPML translation. New translations remain draft; existing content keeps its status.', array( 'proposal_id' => self::uuid_schema() ), array( 'proposal_id' ), static fn( array $input ) => self::proposals()->apply( (string) $input['proposal_id'] ), false );
		self::ability(
			'set-status',
			'Set content status',
			'Set draft, pending, private, or publish status. Trash and delete are intentionally unavailable.',
			array( 'post_id' => self::post_id_schema(), 'status' => array( 'type' => 'string', 'enum' => array( 'draft', 'pending', 'private', 'publish' ) ) ),
			array( 'post_id', 'status' ),
			static fn( array $input ) => self::proposals()->set_status( (int) $input['post_id'], (string) $input['status'] ),
			false
		);
		self::ability(
			'list-audit',
			'List MCP audit records',
			'List MCP operations visible to the current user. Administrators can see all records.',
			array( 'post_id' => self::post_id_schema(), 'ability' => array( 'type' => 'string' ), 'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20 ) ),
			array(),
			static fn( array $input ) => self::audit()->list( $input ),
			true
		);
		self::ability( 'get-audit', 'Get MCP audit record', 'Read operation metadata and before or after snapshots when authorized.', array( 'audit_id' => self::uuid_schema() ), array( 'audit_id' ), static fn( array $input ) => self::audit()->get( (string) $input['audit_id'] ), true );
		self::ability( 'restore-audit', 'Restore MCP audit snapshot', 'Restore the before snapshot of a mutating MCP operation. The restore itself is audited and creates a WordPress revision.', array( 'audit_id' => self::uuid_schema() ), array( 'audit_id' ), static fn( array $input ) => self::proposals()->restore( (string) $input['audit_id'] ), false );
	}

	private static function ability( string $name, string $label, string $description, array $properties, array $required, callable $execute, bool $read_only ): void {
		wp_register_ability(
			'wpml-content/' . $name,
			array(
				'label' => $label,
				'description' => $description,
				'category' => 'wpml-content',
				'input_schema' => array_filter( array( 'type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false ), static fn( $value ) => array() !== $value ),
				'output_schema' => array( 'type' => 'object', 'additionalProperties' => true ),
				'execute_callback' => static fn( array $input ) => self::audit()->run( $name, $input, $execute ),
				'permission_callback' => static fn(): bool => is_user_logged_in(),
				'meta' => array(
					'public' => true,
					'show_in_rest' => true,
					'annotations' => array( 'readOnlyHint' => $read_only, 'destructiveHint' => false, 'idempotentHint' => $read_only || in_array( $name, array( 'create-proposal', 'apply-proposal', 'set-status', 'restore-audit' ), true ) ),
				),
			)
		);
	}

	/** @return array<string,mixed> */
	private static function post_id_schema(): array {
		return array( 'type' => 'integer', 'minimum' => 1 );
	}

	/** @return array<string,mixed> */
	private static function uuid_schema(): array {
		return array( 'type' => 'string', 'format' => 'uuid' );
	}

	private static function policy(): Policy {
		return self::$policy ??= new Policy();
	}

	private static function packages(): PackageBuilder {
		return self::$packages ??= new PackageBuilder( new WpmlGateway(), new StructureGuard(), self::policy() );
	}

	private static function audit(): AuditService {
		return self::$audit ??= new AuditService();
	}

	private static function proposals(): ProposalService {
		return self::$proposals ??= new ProposalService( self::packages(), new WpmlGateway(), self::policy(), self::audit() );
	}
}
