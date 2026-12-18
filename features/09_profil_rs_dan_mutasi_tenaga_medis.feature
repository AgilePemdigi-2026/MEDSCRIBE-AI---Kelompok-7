Feature: Profil RS dan Mutasi Tenaga Medis
  In order to keep hospital data and staff placement up to date
  As a hospital admin
  I want to edit my hospital profile and transfer medical staff between hospitals

  Background:
    Given I am logged in as the admin of "RS Universitas Airlangga (RSUA)"

  Scenario: Update Hospital Profile
    When I open the "Profil RS" page
    And I fill in "Telepon" with "(031) 5916290" and "Email" with "info@rsua.ac.id"
    And I save the profile
    Then I should see the message "Data fasilitas berhasil diperbarui."

  Scenario: Failed Update Without City
    When I clear the "Kota/kabupaten" field and save the profile
    Then I should see the message "Kota/kabupaten wajib diisi."

  Scenario: Release a Staff to Another Hospital
    Given an active doctor "dr. Rina Anggraini, Sp.PD" at my hospital
    When I choose to transfer "dr. Rina Anggraini, Sp.PD" to "RSUD Dr. Soetomo" with the reason "Penugasan baru"
    And I press "Lepas"
    Then I should see the message "Permintaan mutasi dr. Rina Anggraini, Sp.PD ke RSUD Dr. Soetomo terkirim. Menunggu persetujuan admin rumah sakit tujuan."

  Scenario: Destination Admin Approves the Transfer
    Given a pending transfer of "dr. Rina Anggraini, Sp.PD" from RSUA to "RSUD Dr. Soetomo"
    And I log out and log in as the admin of "RSUD Dr. Soetomo"
    When I press "Setujui" on the incoming request
    Then I should see the message "dr. Rina Anggraini, Sp.PD kini bertugas di RSUD Dr. Soetomo."
    And the doctor's No. SIP should be emptied
    And the old No. SIP should be kept in the practice license history

  Scenario: Request a Staff That Is Already in My Hospital
    When I request a staff with the email of a doctor already working at my hospital
    Then I should see the message "Tenaga medis ini sudah bertugas di rumah sakit Anda."

  Scenario: Destination Admin Rejects the Transfer
    Given a pending transfer of "dr. Rina Anggraini, Sp.PD" from RSUA to "RSUD Dr. Soetomo"
    And I log out and log in as the admin of "RSUD Dr. Soetomo"
    When I press "Tolak" on the incoming request with the reason "Formasi dokter penuh"
    Then I should see the message "Permintaan mutasi dr. Rina Anggraini, Sp.PD ditolak."
    And the transfer status should be "Ditolak"
    And "dr. Rina Anggraini, Sp.PD" should still work at RSUA with the same No. SIP

  Scenario: Request a Staff From Another Hospital
    Given an active nurse "Ners Pindahan" works at "RSUD Dr. Soetomo"
    When I request a staff with the email of "Ners Pindahan" and the reason "Kebutuhan poliklinik"
    Then I should see the message "Permintaan untuk Ners Pindahan terkirim. Menunggu persetujuan admin RSUD Dr. Soetomo."
    And a pending transfer from "RSUD Dr. Soetomo" to RSUA should be recorded
