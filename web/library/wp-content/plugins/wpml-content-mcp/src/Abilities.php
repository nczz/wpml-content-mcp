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
		wp_register_ability_category(
			'wpml-content',
			array(
				'label' => __( 'WPML Content', 'wpml-content-mcp' ),
				'description' => __( 'Audited WordPress content editing, WPML translation, publishing, and restore workflows.', 'wpml-content-mcp' ),
			)
		);
	}

	public static function register(): void {
		self::ability(
			'list-post-types',
			__( 'List post types', 'wpml-content-mcp' ),
			__( 'Discover every CPT available to the current user and whether WPML translates it.', 'wpml-content-mcp' ),
			array(),
			array(),
			static fn( array $input ) => self::packages()->post_types(),
			true
		);
		self::ability(
			'list-languages',
			__( 'List WPML languages', 'wpml-content-mcp' ),
			__( 'List WPML language codes and active or hidden state.', 'wpml-content-mcp' ),
			array(),
			array(),
			static fn( array $input ) => self::packages()->languages(),
			true
		);
		self::ability(
			'search',
			__( 'Search content', 'wpml-content-mcp' ),
			__( 'Search across allowed WordPress post types and WPML languages. Omit post_type to search all allowed CPTs.', 'wpml-content-mcp' ),
			array(
				'post_type' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'pattern' => '^[a-z0-9_-]+$' ),
				'search' => array( 'type' => 'string', 'maxLength' => 500, 'default' => '' ),
				'language' => self::language_schema(),
				'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20 ),
			),
			array(),
			static fn( array $input ) => self::packages()->search( $input ),
			true
		);
		self::ability(
			'get',
			__( 'Get content', 'wpml-content-mcp' ),
			__( 'Read content, editable segments, segment labels, and its WPML relationship.', 'wpml-content-mcp' ),
			array( 'post_id' => self::post_id_schema() ),
			array( 'post_id' ),
			static fn( array $input ) => self::packages()->describe( (int) $input['post_id'] ),
			true
		);
		self::ability(
			'prepare',
			__( 'Prepare edit or translation', 'wpml-content-mcp' ),
			__( 'Build the authoritative source_edit or translation package. Always use the returned segment IDs unchanged.', 'wpml-content-mcp' ),
			array(
				'mode' => array( 'type' => 'string', 'enum' => array( 'source_edit', 'translation' ) ),
				'post_id' => self::post_id_schema(),
				'target_language' => self::language_schema(),
			),
			array( 'mode', 'post_id' ),
			static fn( array $input ) => self::packages()->prepare( (string) $input['mode'], (int) $input['post_id'], isset( $input['target_language'] ) ? (string) $input['target_language'] : null ),
			true
		);
		self::ability(
			'create-proposal',
			__( 'Create proposal', 'wpml-content-mcp' ),
			__( 'Stage an edit or WPML translation without changing content. Structural differences are warnings unless strict mode is configured.', 'wpml-content-mcp' ),
			array(
				'mode' => array( 'type' => 'string', 'enum' => array( 'source_edit', 'translation' ) ),
				'post_id' => self::post_id_schema(),
				'target_language' => self::language_schema(),
				'segments' => array( 'type' => 'object', 'maxProperties' => 2000, 'additionalProperties' => array( 'type' => 'string', 'maxLength' => 500000 ) ),
				'idempotency_key' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 100 ),
			),
			array( 'mode', 'post_id', 'segments', 'idempotency_key' ),
			static fn( array $input ) => self::proposals()->create( $input ),
			false
		);
		self::ability(
			'validate-proposal',
			__( 'Validate proposal', 'wpml-content-mcp' ),
			__( 'Recheck content hashes, policy, WPML job state, and structure before apply.', 'wpml-content-mcp' ),
			array( 'proposal_id' => self::uuid_schema() ),
			array( 'proposal_id' ),
			static fn( array $input ) => self::proposals()->validate( (string) $input['proposal_id'] ),
			true
		);
		self::ability(
			'apply-proposal',
			__( 'Apply proposal', 'wpml-content-mcp' ),
			__( 'Apply an audited source edit or WPML translation. New translations remain draft; existing content keeps its status.', 'wpml-content-mcp' ),
			array( 'proposal_id' => self::uuid_schema() ),
			array( 'proposal_id' ),
			static fn( array $input ) => self::proposals()->apply( (string) $input['proposal_id'] ),
			false
		);
		self::ability(
			'set-status',
			__( 'Set content status', 'wpml-content-mcp' ),
			__( 'Set draft, pending, private, or publish status. Trash and delete are intentionally unavailable.', 'wpml-content-mcp' ),
			array( 'post_id' => self::post_id_schema(), 'status' => array( 'type' => 'string', 'enum' => array( 'draft', 'pending', 'private', 'publish' ) ) ),
			array( 'post_id', 'status' ),
			static fn( array $input ) => self::proposals()->set_status( (int) $input['post_id'], (string) $input['status'] ),
			false
		);
		self::ability(
			'list-audit',
			__( 'List MCP audit records', 'wpml-content-mcp' ),
			__( 'List MCP operations visible to the current user. Administrators can see all records.', 'wpml-content-mcp' ),
			array( 'post_id' => self::post_id_schema(), 'ability' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 100, 'pattern' => '^[a-z0-9_-]+$' ), 'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20 ) ),
			array(),
			static fn( array $input ) => self::audit()->list( $input ),
			true
		);
		self::ability(
			'get-audit',
			__( 'Get MCP audit record', 'wpml-content-mcp' ),
			__( 'Read operation metadata and before or after snapshots when authorized.', 'wpml-content-mcp' ),
			array( 'audit_id' => self::uuid_schema() ),
			array( 'audit_id' ),
			static fn( array $input ) => self::audit()->get( (string) $input['audit_id'] ),
			true
		);
		self::ability(
			'restore-audit',
			__( 'Restore MCP audit snapshot', 'wpml-content-mcp' ),
			__( 'Restore the before snapshot of a mutating MCP operation. The restore itself is audited and creates a WordPress revision.', 'wpml-content-mcp' ),
			array( 'audit_id' => self::uuid_schema() ),
			array( 'audit_id' ),
			static fn( array $input ) => self::proposals()->restore( (string) $input['audit_id'] ),
			false
		);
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

	/** @return array<string,mixed> */
	private static function language_schema(): array {
		return array( 'type' => 'string', 'minLength' => 2, 'maxLength' => 16, 'pattern' => '^[A-Za-z0-9_-]+$' );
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
