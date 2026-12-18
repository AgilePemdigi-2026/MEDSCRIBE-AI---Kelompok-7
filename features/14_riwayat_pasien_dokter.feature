Feature: Riwayat Pasien untuk Dokter
  In order to consider previous examinations
  As a clinic doctor
  I want to see the patient list and visit history at my hospital

  Background:
    Given I am logged in as a doctor at "RS Universitas Airlangga (RSUA)"

  Scenario: Search Patient in the Patient List
    Given "Ahmad Fauzi BDD" is a patient at my hospital
    And "Ahmad Sutrisno BDD" is a patient at "RSUD Dr. Soetomo"
    And "Budi Hartono BDD" is a patient at my hospital
    When I open "Daftar Pasien" and search "Ahmad"
    Then I should see "Ahmad Fauzi BDD"
    And I should not see "Ahmad Sutrisno BDD"
    And I should not see "Budi Hartono BDD"

  Scenario: Read Another Doctor's Finalized Record
    Given a finalized visit of my patient examined by another doctor at my hospital
    When I open that visit from the patient history
    Then I should see the medical record in read-only mode

  Scenario: Blocked From Another Doctor's Unfinished Visit
    Given an unfinished visit assigned to another doctor
    When I open that visit
    Then I should receive a "403 Forbidden" response with "Kunjungan ini ditugaskan kepada dokter lain."

  Scenario: Blocked From a Patient of Another Hospital
    When I open the history of a patient from "RSUD Dr. Soetomo"
    Then I should receive a "403 Forbidden" response

  Scenario: Nurse Cannot Open the Doctor Patient List
    Given I log out and log in as a nurse at "RS Universitas Airlangga (RSUA)"
    When I open "/dokter/pasien"
    Then I should be redirected to "/perawat/dashboard"
    And I should not see any SOAP content
