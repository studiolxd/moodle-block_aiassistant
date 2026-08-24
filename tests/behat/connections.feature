@block @block_aiassistant
Feature: Manage AI provider connections
  In order to later use an AI provider for chat or embeddings
  As an administrator
  I need to create and see the status of named provider connections

  @javascript
  Scenario: An administrator creates a disabled OpenAI connection
    Given I log in as "admin"
    And I navigate to "Plugins > Blocks > AI assistant > AI provider connections" in site administration
    And I should see "No provider connections have been created yet."
    When I follow "Add connection"
    And I set the following fields to these values:
      | Name | My test connection |
    And I set the field "Provider" to "OpenAI"
    And I set the field "Enabled" to "0"
    And I set the field "API key" to "sk-test-not-a-real-key"
    And I press "Save changes"
    Then I should see "The connection has been created."
    And I should see "My test connection" in the "My test connection" "table_row"
    And I should see "OpenAI" in the "My test connection" "table_row"
    And I should see "Disabled" in the "My test connection" "table_row"

  Scenario: The connection form requires a name
    Given I log in as "admin"
    And I navigate to "Plugins > Blocks > AI assistant > AI provider connections" in site administration
    And I follow "Add connection"
    When I press "Save changes"
    Then I should see "Required" in the "Name" "form_row"

  @javascript @accessibility
  Scenario: The connection form meets accessibility standards
    Given I log in as "admin"
    And I navigate to "Plugins > Blocks > AI assistant > AI provider connections" in site administration
    And I follow "Add connection"
    Then the page should meet accessibility standards
