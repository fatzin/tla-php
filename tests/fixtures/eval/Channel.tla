---- MODULE Channel ----
CONSTANT Data
VARIABLE chan
TypeOK == chan \in Data
Send(d) == chan' = d
Changed == chan' /= chan
====
