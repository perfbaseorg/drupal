<?php

namespace Perfbase\Drupal\Tests\Unit;

use Perfbase\Drupal\Support\FilterMatcher;
use PHPUnit\Framework\TestCase;

/**
 *
 */
class FilterMatcherTest extends TestCase {

  /**
   *
   */
  public function testMatchesWildcardRegexAndGlob(): void {
    $this->assertTrue(FilterMatcher::matches(['GET /admin/config'], ['*']));
    $this->assertTrue(FilterMatcher::matches(['queue.email_send'], ['/email_/']));
    $this->assertTrue(FilterMatcher::matches(['drush cache:rebuild'], ['drush*']));
  }

  /**
   *
   */
  public function testPassesFiltersRequiresIncludeAndRejectsExclude(): void {
    $include = ['http' => ['GET /admin/*']];
    $exclude = ['http' => ['GET /admin/private*']];

    $this->assertTrue(FilterMatcher::passesFilters(['GET /admin/config'], $include, $exclude, 'http'));
    $this->assertFalse(FilterMatcher::passesFilters(['GET /admin/private'], $include, $exclude, 'http'));
    $this->assertFalse(FilterMatcher::passesFilters(['GET /user/login'], $include, $exclude, 'http'));
  }

  /**
   *
   */
  public function testInvalidRegexDoesNotRaiseMatchAndFallsThrough(): void {
    $this->assertFalse(FilterMatcher::matches(['GET /admin/config'], ['/[unterminated/']));
  }

}
