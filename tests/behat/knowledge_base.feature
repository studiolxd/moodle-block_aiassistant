@block @block_aiassistant
Feature: Manage an assistant's knowledge base documents
  In order to let an assistant search relevant material
  As a user with the manageknowledge capability
  I need to upload documents and see their processing status

  Background:
    Given I log in as "admin"
    And I navigate to "Plugins > Blocks > AI assistant > AI assistants" in site administration
    And I follow "Create assistant"
    And I set the following fields to these values:
      | Name | Knowledge test assistant |
    And I press "Save changes"
    And I should see "Knowledge test assistant"
    And I click on "Configure" "link" in the "Knowledge test assistant" "table_row"
    And I follow "Manage knowledge base documents"

  @javascript @_file_upload
  Scenario: Uploading a plain text document queues it for processing
    Given I should see "No documents have been uploaded to this knowledge base yet."
    When I upload "/blocks/aiassistant/tests/fixtures/sample.txt" file to "Document" filemanager
    And I press "Upload"
    Then I should see "Document uploaded. It will be searchable once processing finishes."
    And I should see "sample.txt" in the "sample.txt" "table_row"
    And I should see "Pending" in the "sample.txt" "table_row"

  @javascript @accessibility
  Scenario: The knowledge base management page meets accessibility standards
    Then the page should meet accessibility standards
