@block @block_aiassistant
Feature: Add and configure an AI assistant block placement
  In order to offer an AI assistant inside a course
  As a teacher
  I need to add the block and either reuse or create an assistant for it

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email |
      | teacher1 | Teacher   | 1        | teacher1@example.com |
    And the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | 0        |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |

  Scenario: The block reports it is not configured until an assistant is chosen
    Given I am on the "Course 1" course page logged in as teacher1
    And I turn editing mode on
    When I add the "AI assistant" block
    Then I should see "This AI assistant placement is not configured yet." in the "AI assistant" "block"

  Scenario: A teacher creates a new inline assistant while configuring the block
    Given I am on the "Course 1" course page logged in as teacher1
    And I turn editing mode on
    And I add the "AI assistant" block
    When I configure the "AI assistant" block
    And I set the following fields to these values:
      | Chat presentation      | Inside the block |
      | Name                   | Course helper     |
    And I press "Save changes"
    Then I should see "Customise this placement" in the "AI assistant" "block"
    And I should not see "This AI assistant placement is not configured yet." in the "AI assistant" "block"

  @javascript @accessibility
  Scenario: The block configuration form meets accessibility standards
    Given I am on the "Course 1" course page logged in as teacher1
    And I turn editing mode on
    And I add the "AI assistant" block
    When I configure the "AI assistant" block
    Then the page should meet accessibility standards
