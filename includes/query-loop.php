<?php
/**
 * Query Loop integration.
 *
 * Adds optional keys to the `query` attribute of core/query blocks:
 *
 * - "related": "yarpp"        Posts come from yarpp_get_related(), in YARPP order.
 * - "excludeCurrent": true    Skip the post that is currently viewed.
 * - "excludeDisplayed": true  Skip posts already shown by earlier Query Loops in this request.
 * - "requireThumbnail": true  Only posts with a featured image.
 * - "hideEmpty": true         Render nothing, including inner headings, when no posts are found.
 * - "minPosts": 3             Render nothing when fewer posts are found. Hidden posts don't count as displayed.
 */

defined( 'ABSPATH' ) || exit;

const LIST_YARPP_BLOCK_QUERY_VAR = 'list_yarpp_block_query_id';

/**
 * Returns the ID of the currently viewed singular post.
 */
function list_yarpp_block_current_post_id()
{
  return is_singular() ? (int) get_queried_object_id() : 0;
}

/**
 * Returns YARPP related post IDs, memoized per request.
 */
function list_yarpp_block_related_ids( $post_id, $limit )
{
  static $cache = array();

  if ( ! $post_id || ! function_exists( 'yarpp_get_related' ) ) {
    return array();
  }

  $key = $post_id . ':' . $limit;

  if ( ! isset( $cache[ $key ] ) ) {
    $related = yarpp_get_related( array( 'limit' => $limit ), $post_id );
    $ids     = is_array( $related ) ? array_map( 'absint', wp_list_pluck( $related, 'ID' ) ) : array();

    $cache[ $key ] = array_values( array_diff( $ids, array( 0, $post_id ) ) );
  }

  return $cache[ $key ];
}

/**
 * Returns the post IDs found per Query Loop in this request, keyed by queryId.
 */
function &list_yarpp_block_query_posts()
{
  static $posts = array();

  return $posts;
}

/**
 * Returns the post IDs displayed by Query Loops in this request.
 */
function list_yarpp_block_displayed_ids()
{
  $posts = list_yarpp_block_query_posts();

  return $posts ? array_values( array_unique( array_merge( ...array_values( $posts ) ) ) ) : array();
}

/**
 * Applies the optional query keys to Query Loop queries.
 */
function list_yarpp_block_query_vars( $query, $block )
{
  $options = isset( $block->context['query'] ) && is_array( $block->context['query'] ) ? $block->context['query'] : array();
  $post_id = list_yarpp_block_current_post_id();
  $exclude = isset( $query['post__not_in'] ) ? (array) $query['post__not_in'] : array();

  $query[ LIST_YARPP_BLOCK_QUERY_VAR ] = isset( $block->context['queryId'] ) ? (int) $block->context['queryId'] : 0;

  if ( isset( $options['related'] ) && 'yarpp' === $options['related'] ) {
    $limit = isset( $query['posts_per_page'] ) && $query['posts_per_page'] > 0 ? (int) $query['posts_per_page'] : 3;
    $ids   = list_yarpp_block_related_ids( $post_id, $limit );

    $query['post__in'] = $ids ? $ids : array( 0 );
    $query['orderby']  = 'post__in';
  }

  if ( ! empty( $options['excludeCurrent'] ) && $post_id ) {
    $exclude[] = $post_id;
  }

  if ( ! empty( $options['excludeDisplayed'] ) ) {
    $exclude = array_merge( $exclude, list_yarpp_block_displayed_ids() );
  }

  if ( $exclude ) {
    $query['post__not_in'] = array_values( array_unique( array_map( 'absint', $exclude ) ) );
  }

  if ( ! empty( $options['requireThumbnail'] ) ) {
    $meta_query   = isset( $query['meta_query'] ) ? (array) $query['meta_query'] : array();
    $meta_query[] = array(
      'key'     => '_thumbnail_id',
      'compare' => 'EXISTS',
    );

    $query['meta_query'] = $meta_query;
  }

  return $query;
}

add_filter( 'query_loop_block_query_vars', 'list_yarpp_block_query_vars', 10, 2 );

/**
 * Remembers which posts each Query Loop displayed.
 */
function list_yarpp_block_track_posts( $posts, $query )
{
  if ( null === $query->get( LIST_YARPP_BLOCK_QUERY_VAR, null ) ) {
    return $posts;
  }

  $registry = &list_yarpp_block_query_posts();

  $registry[ (int) $query->get( LIST_YARPP_BLOCK_QUERY_VAR ) ] = array_map( 'absint', wp_list_pluck( $posts, 'ID' ) );

  return $posts;
}

add_filter( 'the_posts', 'list_yarpp_block_track_posts', 10, 2 );

/**
 * Hides Query Loops that found fewer posts than "minPosts", or none with "hideEmpty".
 */
function list_yarpp_block_hide_empty_query( $content, $parsed_block )
{
  $options   = isset( $parsed_block['attrs']['query'] ) ? $parsed_block['attrs']['query'] : array();
  $min_posts = isset( $options['minPosts'] ) ? absint( $options['minPosts'] ) : 0;

  if ( ! empty( $options['hideEmpty'] ) ) {
    $min_posts = max( $min_posts, 1 );
  }

  if ( ! $min_posts ) {
    return $content;
  }

  $query_id = isset( $parsed_block['attrs']['queryId'] ) ? (int) $parsed_block['attrs']['queryId'] : 0;
  $registry = &list_yarpp_block_query_posts();
  $found    = isset( $registry[ $query_id ] ) ? count( $registry[ $query_id ] ) : 0;

  if ( $found >= $min_posts ) {
    return $content;
  }

  unset( $registry[ $query_id ] );

  return '';
}

add_filter( 'render_block_core/query', 'list_yarpp_block_hide_empty_query', 10, 2 );

/**
 * Registers a "YARPP Related Posts" variation of the Query Loop block.
 */
function list_yarpp_block_query_variation( $variations, $block_type )
{
  if ( 'core/query' !== $block_type->name ) {
    return $variations;
  }

  $variations[] = array(
    'name'        => 'list-yarpp-block/related-posts',
    'title'       => __( 'YARPP Related Posts', 'list-yarpp-block' ),
    'description' => __( 'Related posts from YARPP, displayed with the Query Loop block.', 'list-yarpp-block' ),
    'category'    => 'theme',
    'keywords'    => array( 'yarpp', 'related' ),
    'scope'       => array( 'inserter', 'block' ),
    'isActive'    => array( 'query.related' ),
    'attributes'  => array(
      'query' => array(
        'perPage'        => 3,
        'pages'          => 0,
        'offset'         => 0,
        'postType'       => 'post',
        'order'          => 'desc',
        'orderBy'        => 'date',
        'inherit'        => false,
        'related'        => 'yarpp',
        'excludeCurrent' => true,
        'hideEmpty'      => true,
      ),
    ),
    'innerBlocks' => array(
      array(
        'core/heading',
        array(
          'level'   => 3,
          'content' => __( 'Related Posts', 'list-yarpp-block' ),
        ),
      ),
      array(
        'core/post-template',
        array(
          'layout' => array(
            'type'        => 'grid',
            'columnCount' => 3,
          ),
        ),
        array(
          array( 'core/post-featured-image', array( 'isLink' => true ) ),
          array(
            'core/post-title',
            array(
              'level'  => 4,
              'isLink' => true,
            ),
          ),
        ),
      ),
    ),
  );

  return $variations;
}

add_filter( 'get_block_type_variations', 'list_yarpp_block_query_variation', 10, 2 );
