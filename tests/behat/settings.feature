@mod @mod_vimigallery
Feature: Configure a ViMi Gallery activity
  In order to publish and moderate maps
  As a teacher
  I need to create a gallery and choose its comment and compare options

  Background:
    Given the following "courses" exist:
      | fullname | shortname | category | enablecompletion |
      | Course 1 | C1        | 0        | 1                |
    And the following "users" exist:
      | username | firstname | lastname |
      | teacher1 | Teacher   | One      |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |

  Scenario: Teacher creates a gallery with comments and comparison enabled
    Given I am on the "Course 1" course page logged in as teacher1
    And I turn editing mode on
    When I add a "vimigallery" activity to course "Course 1" section "1" and I fill the form with:
      | Name                                  | Shared maps |
      | Allow comments on maps                | 1           |
      | Enable side-by-side comparison        | 1           |
    Then I should see "Shared maps"

  Scenario: Comment and compare settings are available on the form
    Given I am on the "Course 1" course page logged in as teacher1
    And I turn editing mode on
    When I add a "vimigallery" activity to course "Course 1" section "1"
    Then I should see "Allow comments on maps"
    And I should see "Enable side-by-side comparison"
    And I should see "Require comments"

  Scenario: A gallery embedded in the course page does not break the course page
    Given the following "activities" exist:
      | activity     | name         | course | idnumber | displaymode |
      | vimigallery  | Inline album | C1     | gal2     | course      |
    When I am on the "Course 1" course page logged in as teacher1
    # An embedded gallery drops its activity link, so assert the course page
    # itself survived rather than looking for the link.
    Then I should not see "Coding error detected"
    And I should not see "Cannot set this data from _cm_info_view"
    And I should not see "Exception"

  Scenario: A gallery embedded in the course page keeps its maps back until its condition is met
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | student1 | Sam       | Student  | student1@example.com |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | student1 | C1     | student |
    And the following "activities" exist:
      | activity | name | course | idnumber | referencemapjson                                                                        |
      | vimipad  | Pad  | C1     | pad1     | {"profile":"conceptmap","nodes":[{"stableid":"n1","label":"Solution"}],"relations":[]} |
    And the following "activities" exist:
      | activity    | name           | course | idnumber | displaymode | sourcetype | vimipadsource | sourcemode | freshness | allowcomments | availability                                                             |
      | vimigallery | Model solution | C1     | gal2     | course      | vimipad    | pad1          | reference  | static    | 1             | {"op":"&","c":[{"type":"date","d":">=","t":4102444800}],"showc":[true]} |
      | vimigallery | Open gallery   | C1     | gal3     | course      | vimipad    | pad1          | reference  | static    | 1             |                                                                          |
    When I am on the "Course 1" course page logged in as student1
    Then I should see "Available from" in the "Model solution" "activity"
    And ".vimigallery-slide" "css_element" should not exist in the "Model solution" "activity"
    And ".vimigallery-comment-section" "css_element" should not exist in the "Model solution" "activity"
    And I log out
    And I am on the "Course 1" course page logged in as teacher1
    And ".vimigallery-slide .vimigallery-comment-section" "css_element" should exist in the "Model solution" "activity"
