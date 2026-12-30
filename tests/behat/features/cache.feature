Feature: Purge the Pantheon page cache with WP-CLI

  Background:
    Given a WP install
    And a wp-content/mu-plugins/papc.php file:
      """
      <?php
      // Stand-ins for the Pantheon platform functions: print each purge, or fail when PURGE_FAILS is set.
      function papc_test_purge( $type, $items = [] ) {
        if ( getenv( 'PURGE_FAILS' ) ) {
          throw new Exception( 'Edge unavailable' );
        }
        echo "edge {$type}: " . implode( ' ', $items ) . "\n";
      }
      function pantheon_clear_edge_keys( $keys ) {
        papc_test_purge( 'keys', $keys );
      }
      function pantheon_clear_edge_paths( $paths ) {
        papc_test_purge( 'paths', $paths );
      }
      function pantheon_clear_edge_all() {
        papc_test_purge( 'all' );
      }
      require '{PROJECT_DIR}/../../pantheon-advanced-page-cache.php';
      """

  Scenario Outline: Purge keys and paths
    When I run `wp pantheon cache <command> <items>`
    Then STDOUT should contain:
      """
      edge <type>: <items>
      """
    And STDOUT should contain:
      """
      Success: <message>
      """

    Examples:
      | command    | items       | type  | message       |
      | purge-key  | post-1      | keys  | Purged key.   |
      | purge-key  | post-1 home | keys  | Purged keys.  |
      | purge-path | /           | paths | Purged path.  |
      | purge-path | / /about/   | paths | Purged paths. |

  Scenario Outline: Require at least one key or path
    When I try `wp pantheon cache <command>`
    Then STDOUT should contain:
      """
      usage: wp pantheon cache <command>
      """
    And the return code should be 1

    Examples:
      | command    |
      | purge-key  |
      | purge-path |

  Scenario: Purge everything without a prompt
    When I run `wp pantheon cache purge-all --yes`
    Then STDOUT should contain:
      """
      edge all:
      """
    And STDOUT should contain:
      """
      Success: Purged page cache.
      """
    And STDOUT should not contain:
      """
      Are you sure
      """

  Scenario: Purge everything once confirmed
    When I run `echo y | wp pantheon cache purge-all`
    Then STDOUT should contain:
      """
      Are you sure you want to purge the entire page cache?
      """
    And STDOUT should contain:
      """
      edge all:
      """

  Scenario: Purge nothing when the prompt is declined
    When I run `echo n | wp pantheon cache purge-all`
    Then STDOUT should contain:
      """
      Are you sure you want to purge the entire page cache?
      """
    And STDOUT should not contain:
      """
      edge all:
      """

  Scenario Outline: Report a failed purge as an error
    When I try `PURGE_FAILS=1 wp pantheon cache <command>`
    Then STDERR should contain:
      """
      Error: Edge unavailable
      """
    And the return code should be 1

    Examples:
      | command          |
      | purge-key post-1 |
      | purge-path /     |
      | purge-all --yes  |
