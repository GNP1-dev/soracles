use oracle_datum
use aiken/collection/list
use aiken/primitive/bytearray
use aiken/crypto.{sha2_256}
use cardano/transaction.{InlineDatum, Input, Output, OutputReference, Transaction}
use cardano/assets.{PolicyId, AssetName, quantity_of}
use aiken/interval.{Finite}

// ========== CONFIGURATION ==========

// Oracle configuration - Charli3 OracleFeed
const oracle_policy_id: PolicyId = #"08c56c0fa73748a23c3bc1d9e6a60a4187416fc4ff8fe3475506990e"
const oracle_token_name: AssetName = #"4f7261636c6546656564"

// CHANGED: Production configuration (24 hours for v85 production)
// PREVIOUSLY: const test_wait_time: Int = 900000  // 15 minutes in milliseconds
const production_wait_time: Int = 86400000  // 24 hours in milliseconds

// CHANGED: New 5-tier graded points configuration (accuracy thresholds in 6-decimal format)
// PREVIOUSLY: 4 tiers with different thresholds
// Tier 1: Exact match (4 decimals) = 50,000 points
const threshold_exact: Int = 0          // Exact match to 4 decimals

// Tier 2: ±0.0002 = 10,000 points
const threshold_excellent: Int = 200    // ±0.0002 ADA

// Tier 3: ±0.001 = 1,000 points  
const threshold_great: Int = 1000       // ±0.001 ADA

// Tier 4: ±0.01 = 100 points
const threshold_good: Int = 10000       // ±0.01 ADA

// Tier 5: ±0.1 = 50 points
const threshold_okay: Int = 100000      // ±0.1 ADA

// CHANGED: New 5-tier points values
// PREVIOUSLY: 1000, 500, 100, 50
const points_exact: Int = 50000         // Exact match
const points_excellent: Int = 10000     // ±0.0002
const points_great: Int = 1000          // ±0.001
const points_good: Int = 100            // ±0.01
const points_okay: Int = 50             // ±0.1

// CHANGED: New 4-tier payout configuration
// PREVIOUSLY: tier1=10 ADA (1000pts), tier2=3 ADA (500pts), tier3=1.5 ADA (200pts)
const tier1_points: Int = 50000  // 50,000 points = 100 ADA
const tier1_ada: Int = 100000000 // 100 ADA in lovelace

const tier2_points: Int = 10000  // 10,000 points = 20 ADA
const tier2_ada: Int = 20000000  // 20 ADA in lovelace

const tier3_points: Int = 1000   // 1,000 points = 10 ADA
const tier3_ada: Int = 10000000  // 10 ADA in lovelace

const tier4_points: Int = 200    // 200 points = 5 ADA
const tier4_ada: Int = 5000000   // 5 ADA in lovelace

// Price bounds (sanity checks)
const min_price: Int = 100000  // $0.10
const max_price: Int = 10000000  // $10.00

// ========== TYPES ==========

pub type Prediction {
  prediction_id: ByteArray,
  user_address: ByteArray,
  username: ByteArray,
  price_prediction: Int,
  submitted_time: Int,
}

pub type PointsEntry {
  user_address: ByteArray,
  username: ByteArray,
  points: Int,
}

pub type GameDatum {
  predictions: List<Prediction>,
  points_ledger: List<PointsEntry>,
  admin_pkh: ByteArray,
}

pub type GameRedeemer {
  SubmitPrediction { 
    user_pkh: ByteArray, 
    username: ByteArray, 
    prediction: Int 
  }
  AwardPoints
  PayoutBatch
  RemoveExhaustedUsers {
    users_to_remove: List<ByteArray>  // List of usernames to remove
  }
  EmergencyDrain
}

// ========== ORACLE PRICE EXTRACTION ==========

// Find the oracle UTxO in reference inputs and extract price
fn read_oracle_price(ref_inputs: List<Input>) -> Int {
  when ref_inputs is {
    [] -> fail @"no reference inputs provided"
    [input, ..rest] -> {
      let output = input.output
      let has_oracle = quantity_of(output.value, oracle_policy_id, oracle_token_name) == 1
      
      if has_oracle {
        extract_price_from_output(output)
      } else {
        read_oracle_price(rest)
      }
    }
  }
}

// Extract price from oracle output datum
fn extract_price_from_output(output: Output) -> Int {
  when output.datum is {
    InlineDatum(datum) -> parse_nodefeed_price(datum)
    _ -> fail @"oracle has no inline datum"
  }
}

// Parse Charli3 OracleFeed datum structure
fn parse_nodefeed_price(datum: Data) -> Int {
  // Use Charli3's official parser
  expect oracle_dat: oracle_datum.OracleDatum = datum
  oracle_datum.get_oracle_price(oracle_dat)
}

// ========== HELPER FUNCTIONS ==========

// CHANGED: New 5-tier points calculation system
// PREVIOUSLY: 4-tier system
fn calculate_points(predicted: Int, actual: Int) -> Int {
  let difference = if predicted > actual {
    predicted - actual
  } else {
    actual - predicted
  }
  
  // Check thresholds from most accurate to least accurate
  // Tier 1: Exact match (difference = 0)
  if difference == threshold_exact {
    points_exact
  }
  // Tier 2: ±0.0002 (difference <= 200)
  else if difference <= threshold_excellent {
    points_excellent
  }
  // Tier 3: ±0.001 (difference <= 1000)
  else if difference <= threshold_great {
    points_great
  }
  // Tier 4: ±0.01 (difference <= 10000)
  else if difference <= threshold_good {
    points_good
  }
  // Tier 5: ±0.1 (difference <= 100000)
  else if difference <= threshold_okay {
    points_okay
  }
  // Outside all thresholds: 0 points
  else {
    0
  }
}

// Check if user already has points entry
fn find_points_entry(ledger: List<PointsEntry>, user_addr: ByteArray) -> Option<PointsEntry> {
  when ledger is {
    [] -> None
    [entry, ..rest] -> 
      if entry.user_address == user_addr {
        Some(entry)
      } else {
        find_points_entry(rest, user_addr)
      }
  }
}

// Update or add points for a user
fn update_points_ledger(
  ledger: List<PointsEntry>,
  user_addr: ByteArray,
  username: ByteArray,
  points_to_add: Int
) -> List<PointsEntry> {
  when find_points_entry(ledger, user_addr) is {
    None -> {
      // Add new entry
      let new_entry = PointsEntry {
        user_address: user_addr,
        username: username,
        points: points_to_add,
      }
      [new_entry, ..ledger]
    }
    Some(existing) -> {
      // Update existing entry
      let updated_entry = PointsEntry {
        user_address: existing.user_address,
        username: existing.username,
        points: existing.points + points_to_add,
      }
      list.map(ledger, fn(entry) {
        if entry.user_address == user_addr {
          updated_entry
        } else {
          entry
        }
      })
    }
  }
}

// CHANGED: New 4-tier payout calculation
// PREVIOUSLY: 3 tiers (1000pts=10 ADA, 500pts=3 ADA, 200pts=1.5 ADA)
// Returns (ada_amount, points_to_deduct)
fn calculate_payout(points: Int) -> (Int, Int) {
  if points >= tier1_points {
    (tier1_ada, tier1_points)      // 50,000 pts -> 50 ADA
  } else if points >= tier2_points {
    (tier2_ada, tier2_points)      // 10,000 pts -> 10 ADA
  } else if points >= tier3_points {
    (tier3_ada, tier3_points)      // 1,000 pts -> 3 ADA
  } else if points >= tier4_points {
    (tier4_ada, tier4_points)      // 200 pts -> 1.5 ADA
  } else {
    (0, 0)  // No payout if less than 200 points
  }
}

// Update points ledger after payouts (deduct paid points)
fn process_payouts(ledger: List<PointsEntry>) -> List<PointsEntry> {
  list.map(ledger, fn(entry) {
    let (_, points_deducted) = calculate_payout(entry.points)
    if points_deducted > 0 {
      PointsEntry {
        user_address: entry.user_address,
        username: entry.username,
        points: entry.points - points_deducted,
      }
    } else {
      entry
    }
  })
}

// Remove users from points ledger by username
fn remove_users_from_ledger(
  ledger: List<PointsEntry>,
  users_to_remove: List<ByteArray>
) -> List<PointsEntry> {
  list.filter(ledger, fn(entry) {
    // Keep entry if username is NOT in the removal list
    !list.any(users_to_remove, fn(username_to_remove) {
      entry.username == username_to_remove
    })
  })
}

// ========== MAIN VALIDATOR ==========

validator oracle_prediction {
  spend(
    datum_opt: Option<GameDatum>,
    redeemer: GameRedeemer,
    own_ref: OutputReference,
    tx: Transaction,
  ) {
    expect Some(datum) = datum_opt
    
    when redeemer is {
      // Submit a new prediction
      SubmitPrediction { user_pkh, username, prediction } -> {
        
        // Sanity check on prediction
        expect prediction >= min_price && prediction <= max_price
        
        // Verify admin signature - only admin can submit predictions
        expect list.has(tx.extra_signatories, datum.admin_pkh)
        
        // Find continuing output to same script
        expect Some(own_input) = list.find(tx.inputs, fn(input) { input.output_reference == own_ref })
        let own_addr = own_input.output.address
        
        expect Some(continuing_output) = 
          list.find(tx.outputs, fn(output) { output.address == own_addr })
        
        // Extract continuing datum
        expect InlineDatum(out_dat) = continuing_output.datum
        expect new_datum: GameDatum = out_dat
        
        // Create prediction ID (hash of user PKH for uniqueness)
        let prediction_id = sha2_256(user_pkh)
        
        // Get current time (use tx validity range)
        let submit_time = when tx.validity_range.lower_bound.bound_type is {
          Finite(t) -> t
          _ -> 0
        }
        
        // Create new prediction
        let new_prediction = Prediction {
          prediction_id: prediction_id,
          user_address: user_pkh,
          username: username,
          price_prediction: prediction,
          submitted_time: submit_time,
        }
        
        // Verify new datum has one more prediction
        let old_count = list.length(datum.predictions)
        let new_count = list.length(new_datum.predictions)
        expect new_count == old_count + 1
        
        // Verify points ledger unchanged
        expect new_datum.points_ledger == datum.points_ledger
        
        // Verify admin unchanged
        expect new_datum.admin_pkh == datum.admin_pkh
        
        True
      }
      
      // Award points for mature predictions (partial processing)
      AwardPoints -> {
        // Read oracle price from reference inputs
        let oracle_price = read_oracle_price(tx.reference_inputs)
        
        // Find continuing output
        expect Some(own_input) = list.find(tx.inputs, fn(input) { input.output_reference == own_ref })
        let own_addr = own_input.output.address
        
        expect Some(continuing_output) = 
          list.find(tx.outputs, fn(output) { output.address == own_addr })
        
        // Extract continuing datum
        expect InlineDatum(out_dat) = continuing_output.datum
        expect new_datum: GameDatum = out_dat
        
        // Get current time for maturity check
        let current_time = when tx.validity_range.lower_bound.bound_type is {
          Finite(t) -> t
          _ -> 0
        }
        
        // Split predictions into mature and immature
        // Also process mature ones for points
        // CHANGED: Now uses production_wait_time (24 hours) instead of test_wait_time (15 minutes)
        let result = list.foldl(
          datum.predictions,
          ([], datum.points_ledger),  // (immature_predictions, updated_ledger)
          fn(prediction, acc) {
            let (immature_list, ledger) = acc
            let time_passed = current_time >= prediction.submitted_time + production_wait_time
            
            if time_passed {
              // Mature prediction - award points using new 5-tier system
              let points = calculate_points(prediction.price_prediction, oracle_price)
              let new_ledger = update_points_ledger(
                ledger, 
                prediction.user_address, 
                prediction.username, 
                points
              )
              (immature_list, new_ledger)
            } else {
              // Immature prediction - keep in list
              ([prediction, ..immature_list], ledger)
            }
          }
        )
        
        let (immature_predictions, updated_ledger) = result
        
        // Verify output datum
        // CRITICAL: Immature predictions remain in the datum
        expect new_datum.predictions == immature_predictions
        expect new_datum.points_ledger == updated_ledger
        expect new_datum.admin_pkh == datum.admin_pkh
        
        // Verify admin signature
        expect list.has(tx.extra_signatories, datum.admin_pkh)
        True
      }
      
      // Payout ADA for points (NEW 4-tier system)
      PayoutBatch -> {
        // Find continuing output
        expect Some(own_input) = list.find(tx.inputs, fn(input) { input.output_reference == own_ref })
        let own_addr = own_input.output.address
        
        expect Some(continuing_output) = 
          list.find(tx.outputs, fn(output) { output.address == own_addr })
        
        // Extract continuing datum
        expect InlineDatum(out_dat) = continuing_output.datum
        expect new_datum: GameDatum = out_dat
        
        // Process payouts - deduct points based on NEW 4-tier system
        let updated_ledger = process_payouts(datum.points_ledger)
        
        // Verify output datum
        expect new_datum.predictions == datum.predictions  // Predictions unchanged
        expect new_datum.points_ledger == updated_ledger
        expect new_datum.admin_pkh == datum.admin_pkh
        
        // Note: Actual ADA payout verification would check tx.outputs
        // For now, we trust admin to send correct amounts based on tiers
        
        // Verify admin signature
        expect list.has(tx.extra_signatories, datum.admin_pkh)
        True
      }
      
      // Remove exhausted users from points ledger
      RemoveExhaustedUsers { users_to_remove } -> {
        // Verify admin signature
        expect list.has(tx.extra_signatories, datum.admin_pkh)
        
        // Find continuing output
        expect Some(own_input) = list.find(tx.inputs, fn(input) { input.output_reference == own_ref })
        let own_addr = own_input.output.address
        
        expect Some(continuing_output) = 
          list.find(tx.outputs, fn(output) { output.address == own_addr })
        
        // Extract continuing datum
        expect InlineDatum(out_dat) = continuing_output.datum
        expect new_datum: GameDatum = out_dat
        
        // Remove specified users from ledger
        let cleaned_ledger = remove_users_from_ledger(datum.points_ledger, users_to_remove)
        
        // Verify output datum
        expect new_datum.predictions == datum.predictions  // Predictions unchanged
        expect new_datum.points_ledger == cleaned_ledger   // Users removed (or unchanged if none matched)
        expect new_datum.admin_pkh == datum.admin_pkh
        
        True
      }
      
      // Emergency drain by admin
      EmergencyDrain -> {
        // Verify admin signature
        expect list.has(tx.extra_signatories, datum.admin_pkh)
        True
      }
    }
  }
  
  else(_) {
    fail
  }
}