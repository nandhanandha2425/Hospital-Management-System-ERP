# Pharmacy stock

From the pharmacy dashboard, open **Stock list** to search medicines, filter low stock and inspect batch ledgers. **Receive a batch** requires stock management permission, a new batch number for the medicine, positive units, a future expiry and a unit price. Prices are stored in paise.

StockService records each receipt, dispensing, adjustment and write-off as a signed movement with the resulting balance. Dispensing takes active batches in expiry order, then batch ID. A batch expires at the start of its expiry date in hospital time.

The expiry report groups stock already expired and stock expiring in 1–30, 31–60 and 61–90 days. Head pharmacists can adjust a count or write off the remaining batch with a reason. A write-off deactivates the batch.
