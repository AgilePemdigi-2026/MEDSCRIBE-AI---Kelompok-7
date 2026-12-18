Feature: Profil Tenaga Medis (No. SIP/SIPP)
  In order to have my license number printed on the SOAP document
  As a doctor or nurse
  I want to complete my profile

  Scenario: Doctor Without License Number Is Asked to Complete the Profile
    Given I am an active doctor without a No. SIP
    When I log in
    Then I should be redirected to "/profil"
    And I should see "Lengkapi profil Anda"

  Scenario: Skip Completing the Profile
    Given I am on the "/profil" page without a No. SIP
    When I press "Lewati dulu"
    Then I should be redirected to the doctor dashboard

  Scenario: Save License Number
    Given I am on the "/profil" page
    When I fill in "No. SIP" with "503/1234/SIP-D/436.7.2/2026"
    And I press "Simpan dan lanjutkan"
    Then I should see the message "Profil berhasil disimpan."
    And my next login should go directly to the dashboard

  Scenario: Failed Save With Invalid Characters
    Given I am on the "/profil" page
    When I fill in "No. SIP" with "SIP#123"
    And I press "Simpan dan lanjutkan"
    Then I should see an error that the number may only contain letters, numbers, dots, slashes, and hyphens
