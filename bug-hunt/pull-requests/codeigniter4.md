# codeigniter4/CodeIgniter4

- Branch to send it to: `develop`
- Title: `fix: lost updates in FileHandler::increment() and decrement()`
- Change: [codeigniter4.patch](codeigniter4.patch)
- Needs: commits signed with GPG, and an author who can explain the change

## How it was found

Reading, with one question in mind: is there a read and a write of the same value with nothing around them? It was then reproduced on the real classes, next to a control. TLA-PHP had no part in finding it. Four processes counted to 21 instead of 1,000.

## Text

**Description**

`increment()` of the file cache reads the value, adds to it and saves it, as three steps. Two processes that do it at the same time read the same value, and one of the two updates is lost. The user guide calls it an atomic increment.

With 4 processes that add 250 times each, the counter ended at 21 instead of 1000 (the new test on the old code).

Now the file stays locked from the read to the write. If the file was deleted while the process waited for the lock, it opens the new one. `decrement()` uses `increment()`, so it is fixed too.

**Checklist:**
- [ ] Securely signed commits
- [x] Component(s) with PHPDoc blocks, only if necessary or adds value (without duplication)
- [x] Unit testing, with >80% coverage
- [ ] User guide updated
- [ ] Conforms to style guide
