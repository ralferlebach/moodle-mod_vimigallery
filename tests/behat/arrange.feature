@mod @mod_vimigallery
Feature: Arrange the stored maps of a gallery
  In order to show maps the way I want them
  As a teacher
  I need a hidden map to stay hidden when the gallery is refreshed

  Background:
    Given the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | 0        |
    And the following "users" exist:
      | username | firstname | lastname |
      | teacher1 | Tay       | Teacher  |
      | student1 | Sam       | Student  |
      | student2 | Sky       | Second   |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
      | student2 | C1     | student        |
    And the following "activities" exist:
      | activity | name     | course | idnumber | defaultprofile | collaborationmode |
      | vimipad  | Homework | C1     | pad1     | conceptmap     | 0                 |
    And the following "mod_vimipad > maps" exist:
      | vimipad | user     |
      | pad1    | student1 |
      | pad1    | student2 |

  Scenario: A refresh keeps what the teacher has hidden
    Given I am on the "Course 1" course page logged in as teacher1
    And I turn editing mode on
    And I add a "vimigallery" activity to course "Course 1" section "1" and I fill the form with:
      | Name              | Album                  |
      | Map source        | ViMi Pad activity      |
      | ViMi Pad activity | Homework               |
      | Show              | Current working state  |
      | Freshness         | Static (stored copy)   |
      | Show author names | 1                      |
    And I am on the "Album" "vimigallery activity" page
    And I follow "Arrange maps"
    And I should see "Sam Student"
    And I should see "Sky Second"
    When I click on "//form[input[@value='hide']]/button" "xpath_element" in the "Sam Student" "list_item"
    Then "Show" "icon" should exist in the "Sam Student" "list_item"
    When I press "Refresh from source"
    Then "Show" "icon" should exist in the "Sam Student" "list_item"
    And "Hide" "icon" should exist in the "Sky Second" "list_item"
